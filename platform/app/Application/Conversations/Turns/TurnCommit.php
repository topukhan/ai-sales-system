<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Application\Conversations\ConversationAudit;
use App\Domain\Conversations\Contracts\OutboundReplySender;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;

/** The last check and the saving of an automatic reply, both while the conversation is locked. */
final class TurnCommit
{
    public function __construct(private readonly OutboundReplySender $sender) {}

    /** @return ?string Why the prepared answer must not be used. The chat may have changed while it was prepared. */
    public function refusal(Conversation $conversation, string $claim, Turn $turn): ?string
    {
        if ($conversation->inbox_status === InboxStatus::Closed->value) {
            return $this->drop($conversation, $turn, 'aborted_closed');
        }
        if ($conversation->handling_mode !== HandlingMode::Ai->value) {
            return $this->drop($conversation, $turn, 'aborted_human_takeover');
        }
        if ($conversation->turn_claim !== $claim) {
            // Taken over by another process, or by a person who gave it back. The marks belong to somebody else now.
            return 'claim_lost';
        }
        if ($this->newer($turn, 'merchant')) {
            return $this->drop($conversation, $turn, 'aborted_human_takeover');
        }
        if ($this->newer($turn, 'customer')) {
            $conversation->update([
                'turn_claim' => null,
                'turn_claimed_until' => null,
                'turn_attempts' => 0,
                'turn_next_check_at' => $conversation->reply_due_at->max(now())->addMinute(),
            ]);

            return 'superseded';
        }

        return null;
    }

    /** Saved, not sent: nothing here may claim that the customer has it. */
    public function saveReply(Conversation $conversation, Turn $turn, TurnResult $result): string
    {
        $message = Message::query()->create([
            'tenant_id' => $turn->tenantId,
            'shop_id' => $turn->shopId,
            'conversation_id' => $turn->conversationId,
            'channel_id' => $conversation->channel_id,
            'role' => 'assistant',
            'body' => $result->replyText,
            'read_through_message_id' => $turn->throughMessageId,
            'delivery_status' => 'pending',
            'metadata' => $result->metadata,
        ]);
        $message->update(['delivery_status' => $this->sender->deliverManualReply($conversation, $message)]);
        $conversation->update([
            ...TurnQueue::none(),
            'answered_through_message_id' => $turn->throughMessageId,
            'inbox_status' => InboxStatus::Open->value,
            'waiting_reason' => null,
        ]);

        ConversationAudit::write($conversation, 'ai.reply_saved', [
            ...$result->metadata,
            'message_id' => (int) $message->id,
            'read_through_message_id' => $turn->throughMessageId,
            'delivery_status' => $message->delivery_status,
        ]);

        return 'reply_saved';
    }

    private function drop(Conversation $conversation, Turn $turn, string $outcome): string
    {
        $conversation->update(TurnQueue::none());
        ConversationAudit::write($conversation, "ai.reply_{$outcome}", ['trigger_message_id' => $turn->throughMessageId]);

        return $outcome;
    }

    private function newer(Turn $turn, string $role): bool
    {
        return Message::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)
            ->where('role', $role)->where('id', '>', $turn->throughMessageId)->exists();
    }
}
