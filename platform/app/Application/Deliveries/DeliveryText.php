<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Channels\MetaCodeText;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\MessageDelivery;

/** What the inbox says about a message. Only a proven delivery may read like "sent". */
final class DeliveryText
{
    private const SKIPPED = [
        'human_takeover' => 'a person took over the chat',
        'chat_closed' => 'the chat was closed',
        'newer_message' => 'the customer wrote again first',
        'answered_by_person' => 'a person answered first',
        'wait_is_over' => 'the wait was over before it was sent',
        'auto_reply_off' => 'automatic replies were switched off',
        'window_closed' => 'the customer last wrote more than 24 hours ago',
        'channel_off' => 'the channel is switched off',
        'channel_cannot_send' => 'this channel cannot send yet',
    ];

    /** @return array{state: string, label: string} */
    public static function of(MessageDelivery $delivery, ?Channel $channel): array
    {
        $because = $delivery->provider_code === null ? '' : ' '.MetaCodeText::of($delivery->provider_code);

        return ['state' => $delivery->state->value, 'label' => match ($delivery->state) {
            DeliveryState::Pending => self::waiting($channel),
            DeliveryState::Sending => 'Being sent',
            DeliveryState::FailedRetryable => "Not sent yet. It is tried again.{$because}",
            DeliveryState::Unknown => "Nobody knows if this arrived. Look in the channel's own inbox before you send it again.",
            DeliveryState::FailedPermanent => "Not sent.{$because}",
            DeliveryState::Skipped => self::skipped((string) $delivery->reason),
            DeliveryState::Sent => 'Sent',
            DeliveryState::Delivered => 'Delivered',
            DeliveryState::Read => 'Read',
        }];
    }

    public static function skipped(string $reason): string
    {
        return 'Not sent: '.(self::SKIPPED[$reason] ?? $reason);
    }

    private static function waiting(?Channel $channel): string
    {
        return match (true) {
            $channel?->type === 'website' => 'Waiting until the customer opens the chat',
            $channel !== null && $channel->belongsToMeta() && $channel->connection !== ChannelConnection::Confirmed => 'Not sent yet. It waits until the channel is connected again.',
            default => 'Not sent yet',
        };
    }
}
