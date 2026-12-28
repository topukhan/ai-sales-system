<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Database\Eloquent\Builder;

/** What the channel tells us about messages of the page itself. Lock order: tenant (by the caller), identity, chat, delivery. */
final class ChannelEvidence
{
    public function __construct(private readonly DeliveryResults $results, private readonly OutsideAnswers $outside) {}

    /** @return bool False when it is too early to understand the event. Nothing is stored then. */
    public function record(WebhookEvent $event, InboundEvent $content): bool
    {
        $identity = ChannelIdentity::query()->where('tenant_id', $event->tenant_id)->where('channel_id', $event->channel_id)
            ->where('external_user_id', $content->customerId)->lockForUpdate()->first();

        return match (true) {
            // Reports about a customer we have never written to.
            $identity === null => true,
            $content->kind === EventKind::Echo => $this->echo($event, $identity, $content),
            default => $this->seen($identity, $content),
        };
    }

    private function echo(WebhookEvent $event, ChannelIdentity $identity, InboundEvent $echo): bool
    {
        // Our own reference proves it is ours. The ID of the channel does too, once we have saved it.
        $delivery = $this->deliveries($identity)->where('reference', (string) $echo->reference)->first()
            ?? $this->deliveries($identity)->where('provider_message_id', $echo->messageId)->first();
        if ($delivery !== null) {
            $chat = Conversation::query()->whereKey($delivery->conversation_id)->lockForUpdate()->firstOrFail();
            $locked = MessageDelivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $this->results->proven($chat, $identity, $locked, (string) $echo->messageId, $echo->sentAtMs);

            return true;
        }
        if ($this->deliveries($identity)->where('state', DeliveryState::Sending)->exists()) {
            // It may be the message we are sending right now, seen before the answer to our request is saved.
            return false;
        }

        $this->outside->record($event, $identity, $echo);

        return true;
    }

    private function seen(ChannelIdentity $identity, InboundEvent $content): bool
    {
        $column = $content->kind === EventKind::Read ? 'read_through_ms' : 'delivered_through_ms';
        // Reports can arrive in any order; the latest moment stays.
        $identity->update([$column => max((int) $identity->{$column}, (int) $content->throughMs)]);

        $open = $this->deliveries($identity)->whereIn('state', [DeliveryState::Sent, DeliveryState::Delivered])
            ->where(static fn (Builder $q): Builder => $q->where('sent_at_ms', '<=', max($identity->read_through_ms, $identity->delivered_through_ms))
                ->orWhereIn('provider_message_id', $content->messageIds));
        foreach ($open->orderBy('id')->lockForUpdate()->get() as $delivery) {
            if (in_array($delivery->provider_message_id, $content->messageIds, true)) {
                $delivery->moveTo($content->kind === EventKind::Read ? DeliveryState::Read : DeliveryState::Delivered);
            }
            $this->results->seenThrough($identity, $delivery);
        }

        return true;
    }

    /** @return Builder<MessageDelivery> Everything ever sent to this customer. */
    private function deliveries(ChannelIdentity $identity): Builder
    {
        return MessageDelivery::query()->where('channel_id', $identity->channel_id)
            ->whereIn('conversation_id', Conversation::query()->where('channel_identity_id', $identity->id)->select('id'));
    }
}
