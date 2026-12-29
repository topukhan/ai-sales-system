<?php

declare(strict_types=1);

namespace App\Application\Channels\Inbound;

use App\Domain\Channels\Inbound\AdReference;
use App\Domain\Channels\Inbound\Attachment;
use App\Domain\Channels\Inbound\ChannelEvents;
use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Inbound\Untrusted;

/** Translates the JSON of a Messenger webhook. It only reads; nothing in it is trusted to have the right type. */
final class MessengerWebhook
{
    /** @param  array<array-key, mixed>  $payload @return list<ChannelEvents> */
    public static function read(array $payload): array
    {
        $channels = [];
        foreach (Untrusted::array($payload['entry'] ?? null) as $entry) {
            $entry = Untrusted::array($entry);
            $events = Untrusted::array($entry['messaging'] ?? null);
            $pageId = Untrusted::text($entry['id'] ?? null, 191);
            if ($pageId === '' || $events === []) {
                continue;
            }

            $channels[$pageId] ??= new ChannelEvents($pageId);
            foreach ($events as $event) {
                $channels[$pageId]->add(is_array($event) ? self::event($event) : null);
            }
        }

        return array_values($channels);
    }

    /** @param  array<array-key, mixed>  $event @return ?InboundEvent Null: broken. */
    private static function event(array $event): ?InboundEvent
    {
        $kind = self::kind($event);
        $message = Untrusted::array($event['message'] ?? null);
        $postback = Untrusted::array($event['postback'] ?? null);
        // The page is the sender of an echo, so the customer is on the other side.
        $customerId = Untrusted::key($event[$kind === EventKind::Echo ? 'recipient' : 'sender']['id'] ?? null);
        $key = Untrusted::key($message['mid'] ?? $postback['mid'] ?? null);
        $seen = Untrusted::array($event['delivery'] ?? $event['read'] ?? null);

        if ($kind->isHandled() && $customerId === '' || in_array($kind, [EventKind::Message, EventKind::Echo], true) && $key === '') {
            return null;
        }

        return new InboundEvent(
            kind: $kind,
            key: match (true) {
                $key === '' => self::keyWithoutId($kind, $event),
                $kind === EventKind::Echo => 'echo:'.hash('sha256', $key),
                default => $key,
            },
            customerId: $customerId,
            sentAtMs: Untrusted::positiveInt($event['timestamp'] ?? null),
            text: $kind === EventKind::Postback ? (Untrusted::text($postback['title'] ?? null) ?: 'Button pressed') : Untrusted::text($message['text'] ?? null),
            attachments: in_array($kind, [EventKind::Message, EventKind::Echo], true) ? self::attachments($message) : [],
            referral: AdReference::fromMessenger($message['referral'] ?? $postback['referral'] ?? $event['referral'] ?? null),
            messageId: $kind === EventKind::Echo ? $key : null,
            reference: $kind === EventKind::Echo ? Untrusted::key($message['metadata'] ?? null) : null,
            throughMs: Untrusted::positiveInt($seen['watermark'] ?? null),
            messageIds: array_values(array_filter(array_map(Untrusted::key(...), Untrusted::array($seen['mids'] ?? null)))),
            buttonPayload: $kind === EventKind::Message
                ? (Untrusted::key(Untrusted::array($message['quick_reply'] ?? null)['payload'] ?? null) ?: null)
                : null,
        );
    }

    /** @param  array<array-key, mixed>  $event */
    private static function kind(array $event): EventKind
    {
        return match (true) {
            is_array($event['message'] ?? null) => ! empty($event['message']['is_echo']) ? EventKind::Echo : EventKind::Message,
            is_array($event['postback'] ?? null) => EventKind::Postback,
            isset($event['delivery']) => EventKind::Delivery,
            isset($event['read']) => EventKind::Read,
            is_array($event['referral'] ?? null) => EventKind::Referral,
            default => EventKind::Other,
        };
    }

    /**
     * Some events carry no ID. Sent again they are the same, byte for byte.
     *
     * @param  array<array-key, mixed>  $event
     */
    private static function keyWithoutId(EventKind $kind, array $event): string
    {
        return "{$kind->value}:".hash('sha256', (string) json_encode($event));
    }

    /**
     * @param  array<array-key, mixed>  $message
     * @return list<array<string, string|float>>
     */
    private static function attachments(array $message): array
    {
        $attachments = [];
        foreach (Untrusted::array($message['attachments'] ?? null) as $attachment) {
            $attachment = Untrusted::array($attachment);
            $payload = Untrusted::array($attachment['payload'] ?? null);
            $isSticker = isset($payload['sticker_id']) || isset($message['sticker_id']);
            $attachments[] = ($attachment['type'] ?? null) === 'location'
                ? Attachment::location($payload['coordinates']['lat'] ?? null, $payload['coordinates']['long'] ?? null)
                : Attachment::make($isSticker ? 'sticker' : Untrusted::text($attachment['type'] ?? null), $payload['url'] ?? null);
        }

        // Something arrived that we cannot name. The merchant must still see that the customer wrote.
        return $attachments === [] && Untrusted::text($message['text'] ?? null) === '' ? [Attachment::make('unknown')] : $attachments;
    }
}
