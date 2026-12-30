<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Application\Conversations\AiOutage;
use App\Application\Conversations\ConversationAudit;
use App\Application\Conversations\MerchantQuestions;
use App\Application\Conversations\ServerTexts;
use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\MessageParts;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Conversations\WaitingReason;

/** The last check and the saving of an automatic reply, both while the conversation is locked. */
final class TurnCommit
{
    public function __construct(private readonly Outbox $outbox, private readonly MerchantQuestions $questions) {}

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
        $asked = $this->questions->save($conversation, $turn->throughMessageId, $result->questions);
        $toTell = $result->announce ? [...$this->questions->untold($conversation), ...$asked] : $asked;
        $text = $this->textOf($conversation, (string) $result->replyText, $result->announce && $toTell !== []);

        // The chat first: when the reply is skipped at once, the chat says why it waits.
        $waits = $this->questions->hasOpen($conversation);
        $conversation->update([
            ...TurnQueue::none(),
            ...($result->byAi ? AiOutage::none() : []),
            'answered_through_message_id' => $turn->throughMessageId,
            ...WaitingReason::columns($conversation, $waits ? InboxStatus::WaitingMerchant : InboxStatus::Open, $waits ? 'question_open' : null),
        ]);
        if ($result->byAi) {
            // The notice of an outage that is over, if it still waits.
            $this->outbox->skipOutdated($conversation);
        }
        if ($text === '') {
            return 'nothing_new_to_say';
        }
        $this->add($conversation, $turn, $text, $result->metadata, $toTell);

        return 'reply_saved';
    }

    private function textOf(Conversation $conversation, string $reply, bool $announce): string
    {
        if (! $announce) {
            return $reply;
        }
        $language = ServerTexts::languageOf((int) $conversation->tenant_id, (int) $conversation->id);

        return trim($reply."\n\n".ServerTexts::get(ServerTexts::QUESTION_PASSED_ON, $language));
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<MerchantQuestion>  $toTell
     */
    private function add(Conversation $conversation, Turn $turn, string $text, array $metadata, array $toTell): void
    {
        foreach (MessageParts::of($text) as $part) {
            $message = $this->outbox->add($conversation, MessageOrigin::Ai, $part, [
                'read_after_message_id' => $turn->afterMessageId,
                'read_through_message_id' => $turn->throughMessageId,
                'metadata' => $metadata,
            ]);
            ConversationAudit::write($conversation, 'ai.reply_saved', [
                ...$metadata,
                'message_id' => (int) $message->id,
                'read_through_message_id' => $turn->throughMessageId,
                'delivery_state' => $message->delivery->state->value,
            ]);
        }
        // The sentence about the shop stands at the end.
        $this->questions->told($toTell, $message);
    }

    private function drop(Conversation $conversation, Turn $turn, string $outcome): string
    {
        $conversation->update(TurnQueue::none());
        ConversationAudit::write($conversation, "ai.reply_{$outcome}", ['trigger_message_id' => $turn->throughMessageId]);

        return $outcome;
    }
}
