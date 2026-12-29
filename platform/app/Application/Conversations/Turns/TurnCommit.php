<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Application\Conversations\ConversationAudit;
use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;

/** The last check and the saving of an automatic reply, both while the conversation is locked. */
final class TurnCommit
{
    public function __construct(private readonly Outbox $outbox) {}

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
        // A reply that was on its way when this turn began may have been skipped since. Its messages need an answer too.
        if (Message::customerWroteAfter($conversation, $turn->throughMessageId) || (int) $conversation->answered_through_message_id < $turn->afterMessageId) {
            $conversation->update([
                'turn_claim' => null,
                'turn_claimed_until' => null,
                'turn_attempts' => 0,
                'turn_next_check_at' => $conversation->reply_due_at->max(now())->addMinute(),
            ]);

            return 'superseded';
        }
        if (Message::personAnswered($conversation, $turn->throughMessageId)) {
            return $this->drop($conversation, $turn, 'aborted_answered_by_person');
        }

        return null;
    }

    /** Saved, not sent: nothing here may claim that the customer has it. */
    public function saveReply(Conversation $conversation, Turn $turn, TurnResult $result): string
    {
        // The chat first: when the reply is skipped at once, the chat says why it waits.
        $conversation->update([
            ...TurnQueue::none(),
            'answered_through_message_id' => $turn->throughMessageId,
            'inbox_status' => InboxStatus::Open->value,
            'waiting_reason' => null,
        ]);
        $message = $this->outbox->add($conversation, MessageOrigin::Ai, (string) $result->replyText, [
            'read_after_message_id' => $turn->afterMessageId,
            'read_through_message_id' => $turn->throughMessageId,
            'metadata' => $result->metadata,
        ]);

        ConversationAudit::write($conversation, 'ai.reply_saved', [
            ...$result->metadata,
            'message_id' => (int) $message->id,
            'read_through_message_id' => $turn->throughMessageId,
            'delivery_state' => $message->delivery->state->value,
        ]);

        return 'reply_saved';
    }

    private function drop(Conversation $conversation, Turn $turn, string $outcome): string
    {
        $conversation->update(TurnQueue::none());
        ConversationAudit::write($conversation, "ai.reply_{$outcome}", ['trigger_message_id' => $turn->throughMessageId]);

        return $outcome;
    }
}
