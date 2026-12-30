<?php

declare(strict_types=1);

namespace App\Domain\Conversations;

use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;

/**
 * Why a chat waits, as one rule. That nobody knows whether the customer got a message stays until a person acts or there
 * is proof: nothing that happens by itself may replace or clear it.
 */
final class WaitingReason
{
    public const UNCONFIRMED_SEND = 'delivery_unknown';

    /** @return array{inbox_status: string, waiting_reason: ?string} What to store when something else happens to the chat. */
    public static function columns(Conversation $chat, InboxStatus $status, ?string $reason): array
    {
        return $chat->waiting_reason === self::UNCONFIRMED_SEND
            ? self::of(InboxStatus::WaitingMerchant, self::UNCONFIRMED_SEND)
            : self::of($status, $reason);
    }

    /**
     * The mark is over: what it has hidden shows again.
     *
     * @return array{inbox_status: string, waiting_reason: ?string}
     */
    public static function afterwards(Conversation $chat, InboxStatus $otherwise): array
    {
        return match (true) {
            $otherwise === InboxStatus::WaitingCustomer => self::of($otherwise, null),
            $chat->handling_mode === HandlingMode::Human->value => self::of(InboxStatus::WaitingMerchant, null),
            // The customer was told of the outage, or no further attempt is planned.
            $chat->ai_outage_id !== null && ($chat->ai_outage_failures > 1 || $chat->needs_reply_since === null) => self::of(InboxStatus::WaitingMerchant, $chat->ai_outage_reason),
            $chat->openQuestions()->exists() => self::of(InboxStatus::WaitingMerchant, 'question_open'),
            default => self::of($otherwise, null),
        };
    }

    /** @return array{inbox_status: string, waiting_reason: ?string} */
    private static function of(InboxStatus $status, ?string $reason): array
    {
        return ['inbox_status' => $status->value, 'waiting_reason' => $reason];
    }
}
