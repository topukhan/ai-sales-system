<?php

declare(strict_types=1);

namespace App\Application\Widget;

use App\Application\Channels\Inbound\InboundWebhooks;
use App\Domain\Channels\Inbound\ChannelEvents;
use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a visitor writes in the chat box. It is saved and queued like the event of any other channel, so everything after
 * that is the same.
 */
final class WidgetInbox
{
    public function __construct(private readonly InboundWebhooks $inbound, private readonly WidgetMessages $messages) {}

    /**
     * @param  string  $clientId  The browser's own ID of this message. The same one sent again is the same message.
     * @param  ?int  $seenThrough  Everything up to this message was on the screen when the visitor wrote.
     * @return string The key under which the message appears in the chat.
     */
    public function accept(Channel $channel, ChannelIdentity $visitor, string $clientId, ?string $text, ?string $button, ?int $seenThrough): string
    {
        $key = hash('sha256', "{$visitor->id}|{$clientId}");
        $isRepeat = WebhookEvent::query()->where('tenant_id', $channel->tenant_id)->where('channel_id', $channel->id)
            ->where('external_event_id', $key)->exists();
        $chat = Conversation::query()->where('tenant_id', $visitor->tenant_id)->where('channel_identity_id', $visitor->id)->latest('id')->first();
        abort_if(! $isRepeat && $chat?->inbox_status === InboxStatus::Closed->value, 422, 'This chat is closed. Start a new one.');

        // Before the message is saved: a typed yes counts only for what was shown before it.
        if ($seenThrough !== null) {
            $this->messages->seen($visitor, $seenThrough);
        }
        if (! $isRepeat) {
            $this->save($channel, $this->event($visitor, $key, $text, $button, $chat));
        }

        return $key;
    }

    private function save(Channel $channel, InboundEvent $event): void
    {
        $events = new ChannelEvents((string) $channel->active_identifier);
        $events->add($event);
        $counts = $this->inbound->receive($channel->type, $event->toJson(), [$events]);

        abort_if($counts['dropped_unknown'] > 0, 403, 'This chat is switched off.');
    }

    private function event(ChannelIdentity $visitor, string $key, ?string $text, ?string $button, ?Conversation $chat): InboundEvent
    {
        return new InboundEvent(
            kind: EventKind::Message,
            key: $key,
            customerId: (string) $visitor->external_user_id,
            sentAtMs: now()->getTimestampMs(),
            text: $button === null ? (string) $text : $this->titleOf($chat, $button),
            buttonPayload: $button,
        );
    }

    /** A press sends the payload only. The words are those of the button the visitor was shown. */
    private function titleOf(?Conversation $chat, string $payload): string
    {
        $offered = $chat === null ? [] : Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->whereNotNull('metadata->quick_replies')
            ->whereDoesntHave('delivery', static fn (Builder $q): Builder => $q->whereIn('state', [DeliveryState::Skipped, DeliveryState::FailedPermanent]))
            ->latest('id')->get()->flatMap(static fn (Message $message): array => $message->metadata['quick_replies'])->all();
        $button = collect($offered)->firstWhere('payload', $payload);
        abort_if($button === null, 422, 'This button is no longer there.');

        return (string) $button['title'];
    }
}
