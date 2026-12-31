<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Conversations\ConversationAudit;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Channels\Sending\SendOutcome;
use App\Domain\Channels\Sending\SendResult;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Conversations\WaitingReason;
use App\Domain\Customers\Models\ChannelIdentity;

/** Writes down what became of a message and tells the merchant when somebody has to act. The caller holds the lock on the chat. */
final class DeliveryResults
{
    /** The customer got nothing, and nothing else in the chat says why. */
    private const NEEDS_A_PERSON = ['window_closed', 'channel_off', 'channel_cannot_send', 'auto_reply_off'];

    public function __construct(private readonly MessagingSettings $settings) {}

    /** What the channel answered to the attempt with this claim. Anything but a success counts only while it is running. */
    public function record(Conversation $chat, ChannelIdentity $identity, MessageDelivery $delivery, string $claim, SendResult $result): void
    {
        if ($result->outcome === SendOutcome::Accepted) {
            $this->proven($chat, $identity, $delivery, (string) $result->messageId);

            return;
        }
        if ($delivery->state !== DeliveryState::Sending || $delivery->claim !== $claim) {
            return;
        }

        match ($result->outcome) {
            SendOutcome::NeedsReconnect => $delivery->moveTo(DeliveryState::Pending, ['attempts' => $delivery->attempts - 1, 'next_check_at' => now()]),
            SendOutcome::Unclear => $this->unknown($chat, $delivery, $result->code),
            SendOutcome::TryLater => $this->tryLater($chat, $delivery, $result->code),
            SendOutcome::WindowClosed => $this->failed($chat, $delivery, 'window_closed', $result->code),
            SendOutcome::Refused => $this->failed($chat, $delivery, 'refused', $result->code),
        };
    }

    /**
     * There is evidence that the channel has the message, whatever we believed before.
     *
     * @param  ?int  $sentAtMs  By the clock of the channel, when it told us.
     * @param  DeliveryState  $state  How far it is known to have come.
     */
    public function proven(
        Conversation $chat, ChannelIdentity $identity, MessageDelivery $delivery, string $providerMessageId, ?int $sentAtMs = null,
        DeliveryState $state = DeliveryState::Sent,
    ): void {
        $wasUnknown = $delivery->state === DeliveryState::Unknown;
        // A message that was accepted once keeps that time, also after a failure the channel reported.
        $wasSent = $delivery->sent_at_ms !== null;
        $time = $wasSent ? [] : ['sent_at_ms' => $sentAtMs ?? now()->getTimestampMs()];
        $isNew = $delivery->moveTo($state, ['provider_message_id' => $providerMessageId] + $time) && ! $wasSent;
        if ($isNew) {
            ConversationAudit::write($chat, 'message.sent', $this->facts($delivery) + ['provider_message_id' => $providerMessageId]);
            $this->noteApology($chat, $delivery->message);
        } elseif ($sentAtMs !== null && $delivery->state->isSent()) {
            // Its reports use its own clock, so that time replaces ours.
            $delivery->update(['sent_at_ms' => $sentAtMs]);
        }

        // The customer may have it on the screen before the answer to our request is saved.
        $this->seenThrough($identity, $delivery);
        if ($isNew && $wasUnknown) {
            $this->noLongerUnknown($chat, $delivery);
        }
    }

    /** The channel took the message and says afterwards that it could not deliver it. Nothing is sent again. */
    public function reportedFailed(Conversation $chat, MessageDelivery $delivery, string $providerMessageId, ?int $code): void
    {
        $code = $code === null ? null : (string) $code;
        if (! $delivery->failByReport(['provider_message_id' => $providerMessageId, 'provider_code' => $code])) {
            return;
        }

        ConversationAudit::write($chat, 'message.send_failed', $this->facts($delivery) + ['reason' => MessageDelivery::REPORTED_FAILED, 'code' => $code]);
        $this->waitForPerson($chat, 'delivery_failed');
    }

    private function noteApology(Conversation $chat, Message $message): void
    {
        if (($message->metadata['kind'] ?? null) === HandoffEpisode::APOLOGY) {
            HandoffEpisode::query()->where('conversation_id', $chat->id)->where('episode_id', $message->metadata['episode_id'])->update(['apology_sent_at' => now()]);
            ConversationAudit::write($chat, 'handoff.apology_sent', ['episode_id' => $message->metadata['episode_id'], 'message_id' => (int) $message->id]);
        }
    }

    /** The channel reports only a moment: everything sent until then was delivered, or read. */
    public function seenThrough(ChannelIdentity $identity, MessageDelivery $delivery): void
    {
        if ($delivery->sent_at_ms !== null && $delivery->sent_at_ms <= $identity->read_through_ms) {
            $delivery->moveTo(DeliveryState::Read);
        } elseif ($delivery->sent_at_ms !== null && $delivery->sent_at_ms <= $identity->delivered_through_ms) {
            $delivery->moveTo(DeliveryState::Delivered);
        }
    }

    /** Decided before anything was sent. */
    public function skip(Conversation $chat, MessageDelivery $delivery, string $reason): void
    {
        if (! $delivery->moveTo(DeliveryState::Skipped, ['reason' => $reason])) {
            return;
        }

        ConversationAudit::write($chat, 'message.skipped', $this->facts($delivery) + ['reason' => $reason]);
        if (in_array($reason, self::NEEDS_A_PERSON, true)) {
            $this->waitForPerson($chat, $reason);
        }

        $reply = $delivery->message;
        if ($reason === 'newer_message' && (int) $chat->answered_through_message_id === (int) $reply->read_through_message_id) {
            // What this reply would have answered is open again. The turn of the newer message answers all of it.
            $chat->update(['answered_through_message_id' => (int) $reply->read_after_message_id]);
        }
    }

    /** From here on only evidence changes it. The merchant is told once there was time for an echo. */
    public function unknown(Conversation $chat, MessageDelivery $delivery, ?string $code = null): void
    {
        $claimedAt = $delivery->claimed_at ?? now();
        $delivery->moveTo(DeliveryState::Unknown, ['reason' => 'no_answer', 'provider_code' => $code, 'next_check_at' => $claimedAt->addSeconds(MessageDelivery::CLAIM_SECONDS)]);
        ConversationAudit::write($chat, 'message.send_unknown', $this->facts($delivery) + ['code' => $code]);
    }

    public function stillUnknown(Conversation $chat, MessageDelivery $delivery): void
    {
        $delivery->update(['next_check_at' => null]);
        $this->waitForPerson($chat, WaitingReason::UNCONFIRMED_SEND);
    }

    private function tryLater(Conversation $chat, MessageDelivery $delivery, ?string $code): void
    {
        if ($delivery->attempts >= $this->settings->maxAttempts()) {
            $this->failed($chat, $delivery, 'too_many_attempts', $code);

            return;
        }

        $at = now()->addSeconds($this->settings->retryDelaySeconds($delivery->attempts));
        $delivery->moveTo(DeliveryState::FailedRetryable, ['reason' => 'refused_for_now', 'provider_code' => $code, 'not_before' => $at, 'next_check_at' => $at]);
    }

    private function failed(Conversation $chat, MessageDelivery $delivery, string $reason, ?string $code): void
    {
        $delivery->moveTo(DeliveryState::FailedPermanent, ['reason' => $reason, 'provider_code' => $code]);
        ConversationAudit::write($chat, 'message.send_failed', $this->facts($delivery) + ['reason' => $reason, 'code' => $code]);
        $this->waitForPerson($chat, 'delivery_failed');
    }

    /**
     * The AI stays switched on for the chat: one broken token must not lock every chat of the shop. A chat that waits for
     * its person anyway keeps saying why, unless nobody knows whether a message arrived.
     */
    private function waitForPerson(Conversation $chat, string $reason): void
    {
        $hasBetterReason = $chat->handling_mode === HandlingMode::Human->value && $chat->inbox_status === InboxStatus::WaitingMerchant->value;
        if ($chat->inbox_status !== InboxStatus::Closed->value && (! $hasBetterReason || $reason === WaitingReason::UNCONFIRMED_SEND)) {
            $chat->update(WaitingReason::columns($chat, InboxStatus::WaitingMerchant, $reason));
        }
    }

    private function noLongerUnknown(Conversation $chat, MessageDelivery $delivery): void
    {
        $others = MessageDelivery::query()->where('conversation_id', $chat->id)->where('state', DeliveryState::Unknown)->exists();
        if ($chat->waiting_reason === WaitingReason::UNCONFIRMED_SEND && ! $others) {
            $chat->update(WaitingReason::afterwards($chat, $delivery->origin === MessageOrigin::Member ? InboxStatus::WaitingCustomer : InboxStatus::Open));
        }
    }

    /** @return array<string, mixed> */
    private function facts(MessageDelivery $delivery): array
    {
        return ['message_id' => (int) $delivery->message_id, 'delivery_id' => (int) $delivery->id, 'origin' => $delivery->origin->value];
    }
}
