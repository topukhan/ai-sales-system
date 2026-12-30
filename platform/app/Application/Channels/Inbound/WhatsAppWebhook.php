<?php

declare(strict_types=1);

namespace App\Application\Channels\Inbound;

use App\Domain\Channels\Inbound\Attachment;
use App\Domain\Channels\Inbound\ChannelEvents;
use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Inbound\Untrusted;

/** Translates the JSON of a WhatsApp webhook. It only reads; nothing in it is trusted to have the right type. */
final class WhatsAppWebhook
{
    private const ATTACHMENT_TYPES = ['image' => 'image', 'audio' => 'audio', 'video' => 'video', 'document' => 'file', 'sticker' => 'sticker'];

    private const STATUSES = ['sent' => EventKind::Sent, 'delivered' => EventKind::Delivery, 'read' => EventKind::Read, 'failed' => EventKind::Failed];

    /** @param  array<array-key, mixed>  $payload @return list<ChannelEvents> */
    public static function read(array $payload): array
    {
        $channels = [];
        foreach (Untrusted::array($payload['entry'] ?? null) as $entry) {
            foreach (Untrusted::array($entry['changes'] ?? null) as $change) {
                $value = Untrusted::array($change['value'] ?? null);
                $messages = Untrusted::array($value['messages'] ?? null);
                $statuses = Untrusted::array($value['statuses'] ?? null);
                $phoneNumberId = Untrusted::text($value['metadata']['phone_number_id'] ?? null, 191);
                if ($phoneNumberId === '' || $messages === [] && $statuses === []) {
                    continue;
                }

                $channel = $channels[$phoneNumberId] ??= new ChannelEvents($phoneNumberId);
                foreach ($messages as $message) {
                    $channel->add(is_array($message) ? self::message($message) : null);
                }
                foreach ($statuses as $status) {
                    $channel->add(is_array($status) ? self::status($status) : null);
                }
            }
        }

        return array_values($channels);
    }

    /** @param  array<array-key, mixed>  $message @return ?InboundEvent Null: broken. */
    private static function message(array $message): ?InboundEvent
    {
        $key = Untrusted::key($message['id'] ?? null);
        $senderId = self::customerId($message['from_user_id'] ?? null, $message['from'] ?? null);
        if ($key === '' || $senderId === '') {
            return null;
        }

        $seconds = Untrusted::positiveInt($message['timestamp'] ?? null);
        $attachment = self::attachment($message);
        $button = self::pressedButton($message);

        return new InboundEvent(
            kind: EventKind::Message,
            key: $key,
            customerId: $senderId,
            sentAtMs: self::milliseconds($seconds),
            text: self::text($message),
            attachments: $attachment === null ? [] : [$attachment],
            buttonPayload: Untrusted::key($button['id'] ?? null) ?: null,
        );
    }

    /** A customer with a username may have no phone number, so the user ID comes first. Replies go to the same ID. */
    private static function customerId(mixed $userId, mixed $phone): string
    {
        return Untrusted::key($userId) ?: Untrusted::key($phone);
    }

    private static function milliseconds(?int $seconds): ?int
    {
        return $seconds !== null && $seconds < 10_000_000_000 ? $seconds * 1000 : null;
    }

    /**
     * @param  array<array-key, mixed>  $message
     * @return array<array-key, mixed> The reply button the customer pressed, or nothing.
     */
    private static function pressedButton(array $message): array
    {
        return Untrusted::array(Untrusted::array($message['interactive'] ?? null)['button_reply'] ?? null);
    }

    /** @param  array<array-key, mixed>  $message */
    private static function text(array $message): string
    {
        $button = self::pressedButton($message);
        if ($button !== []) {
            return Untrusted::text($button['title'] ?? null) ?: 'Button pressed';
        }

        $type = Untrusted::text($message['type'] ?? 'text');

        return Untrusted::text($type === 'text' || $type === '' ? ($message['text']['body'] ?? null) : ($message[$type]['caption'] ?? null));
    }

    /**
     * @param  array<array-key, mixed>  $message
     * @return ?array<string, string|float>
     */
    private static function attachment(array $message): ?array
    {
        $type = Untrusted::text($message['type'] ?? 'text');

        return match (true) {
            isset(self::ATTACHMENT_TYPES[$type]) => Attachment::make(self::ATTACHMENT_TYPES[$type], mediaId: $message[$type]['id'] ?? null),
            $type === 'location' => Attachment::location($message['location']['latitude'] ?? null, $message['location']['longitude'] ?? null),
            self::text($message) !== '' => null,
            default => Attachment::make('unknown'),
        };
    }

    /** @param  array<array-key, mixed>  $status @return ?InboundEvent Null: broken. */
    private static function status(array $status): ?InboundEvent
    {
        $id = Untrusted::key($status['id'] ?? null);
        $customerId = self::customerId($status['recipient_user_id'] ?? null, $status['recipient_id'] ?? null);
        if ($id === '' || $customerId === '') {
            return null;
        }
        $kind = self::STATUSES[Untrusted::text($status['status'] ?? null)] ?? EventKind::Other;

        return new InboundEvent(
            kind: $kind,
            key: "{$kind->value}:".hash('sha256', $id),
            customerId: $customerId,
            sentAtMs: self::milliseconds(Untrusted::positiveInt($status['timestamp'] ?? null)),
            reference: Untrusted::key($status['biz_opaque_callback_data'] ?? null) ?: null,
            messageIds: [$id],
            errorCode: Untrusted::positiveInt(Untrusted::array(Untrusted::array($status['errors'] ?? null)[0] ?? null)['code'] ?? null),
        );
    }
}
