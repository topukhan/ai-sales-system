<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use App\Application\Channels\Inbound\InboundEventProcessor;
use App\Application\Channels\Jobs\ProcessInboundEventJob;
use App\Application\Conversations\HandoffTimeouts;
use App\Application\Conversations\Jobs\AnswerConversationJob;
use App\Application\Conversations\Turns\ConversationTurns;
use App\Application\Deliveries\DeliverySender;
use App\Application\Deliveries\Jobs\SendMessagesJob;
use App\Application\Orders\ClaimImages;
use App\Application\Orders\Jobs\FetchClaimImageJob;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Finds saved events, replies and messages to customers that should be done by now and hands them to the queue again, or ends them after the
 * last attempt. Two runs at once are safe: a row is taken by moving its time forward, which only one of them can do.
 */
final class UnfinishedWork
{
    private const BATCH = 100;

    /** Long enough for a busy queue, so that a row waiting there is not queued again every minute. */
    private const LOOK_AGAIN_SECONDS = 300;

    /** The scheduler starts a new run every minute. */
    private const RUN_SECONDS = 50;

    private float $stopAt = 0.0;

    public function __construct(
        private readonly MessagingSettings $settings,
        private readonly InboundEventProcessor $events,
        private readonly ConversationTurns $turns,
        private readonly DeliverySender $sender,
        private readonly HandoffTimeouts $timeouts,
        private readonly ClaimImages $pictures,
    ) {}

    /** @return array{events: int, replies: int, apologies: int, messages: int, given_up: int} */
    public function handOut(): array
    {
        $this->stopAt = microtime(true) + self::RUN_SECONDS;

        $events = $this->takeDue(
            WebhookEvent::query()->where('status', WebhookEvent::RECEIVED),
            'next_attempt_at',
            fn (WebhookEvent $event): bool => $event->attempts >= $this->settings->maxAttempts(),
            fn (WebhookEvent $event) => $this->events->giveUp($event),
            fn (WebhookEvent $event) => ProcessInboundEventJob::dispatch((int) $event->id),
        );
        $replies = $this->takeDue(
            Conversation::query()->whereNotNull('needs_reply_since'),
            'turn_next_check_at',
            fn (Conversation $chat): bool => $chat->turn_attempts >= $this->settings->maxAttempts(),
            fn (Conversation $chat) => $this->turns->giveUp((int) $chat->id),
            fn (Conversation $chat) => AnswerConversationJob::dispatch((int) $chat->id),
        );

        $apologies = $this->takeDue(
            HandoffEpisode::query()->whereNull('resolved_at')->whereNull('first_human_reply_at'),
            'next_check_at',
            static fn (): bool => false,
            static fn () => null,
            fn (HandoffEpisode $episode) => $this->timeouts->apologise((int) $episode->id),
        );
        $deliveries = $this->takeDue(
            // Nothing can go out through a channel that is not connected. Its messages wait without being touched.
            MessageDelivery::query()->where(static fn (Builder $q): Builder => $q->whereNotIn('state', DeliveryState::waiting())
                ->orWhereIn('channel_id', Channel::query()->where('connection', ChannelConnection::Confirmed)->select('id'))),
            'next_check_at',
            static fn (MessageDelivery $delivery): bool => ! in_array($delivery->state, DeliveryState::waiting(), true),
            fn (MessageDelivery $delivery) => $this->sender->settleSilence((int) $delivery->id),
            fn (MessageDelivery $delivery) => SendMessagesJob::dispatch((int) $delivery->conversation_id),
        );

        $pictures = $this->takeDue(
            OrderPaymentSubmission::query()->where('image_state', OrderPaymentSubmission::PICTURE_PENDING),
            'image_check_at',
            fn (OrderPaymentSubmission $claim): bool => $claim->image_attempts >= $this->settings->maxAttempts(),
            fn (OrderPaymentSubmission $claim) => $this->pictures->giveUp((int) $claim->id),
            fn (OrderPaymentSubmission $claim) => FetchClaimImageJob::dispatch((int) $claim->id),
        );

        return [
            'events' => $events['handed_out'],
            'replies' => $replies['handed_out'],
            'apologies' => $apologies['handed_out'],
            'messages' => $deliveries['handed_out'],
            'given_up' => $events['given_up'] + $replies['given_up'] + $deliveries['given_up'] + $pictures['given_up'],
        ];
    }

    /**
     * @template TRow of Model
     *
     * @param  Builder<TRow>  $unfinished
     * @param  Closure(TRow): bool  $isLastAttemptOver
     * @param  Closure(TRow): mixed  $giveUp
     * @param  Closure(TRow): mixed  $dispatch
     * @return array{handed_out: int, given_up: int}
     */
    private function takeDue(Builder $unfinished, string $column, Closure $isLastAttemptOver, Closure $giveUp, Closure $dispatch): array
    {
        $done = ['handed_out' => 0, 'given_up' => 0];

        do {
            $due = (clone $unfinished)->where($column, '<=', now())->orderBy($column)->orderBy('id')->limit(self::BATCH)->get();
            foreach ($due as $row) {
                if (microtime(true) >= $this->stopAt) {
                    return $done;
                }
                if (! $this->take($row, $column)) {
                    continue;
                }

                $isOver = $isLastAttemptOver($row);
                try {
                    // Without a pending dispatch object the queue is asked right here, inside the try.
                    $isOver ? $giveUp($row) : $dispatch($row);
                    $done[$isOver ? 'given_up' : 'handed_out']++;
                } catch (Throwable $e) {
                    report(WorkFailed::during('Handing out unfinished work', $e));
                    $row->newQuery()->whereKey($row->getKey())->whereNotNull($column)->update([$column => now()]);

                    return $done;
                }
            }
        } while ($due->count() === self::BATCH);

        return $done;
    }

    private function take(Model $row, string $column): bool
    {
        /** @var Carbon $seen */
        $seen = $row->getAttribute($column);

        return $row->newQuery()->whereKey($row->getKey())->where($column, $seen)
            ->update([$column => now()->addSeconds(self::LOOK_AGAIN_SECONDS)]) === 1;
    }
}
