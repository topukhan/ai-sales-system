<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Audit\AuditedTransaction;
use App\Application\Deliveries\DeliveryCheck;
use App\Application\Deliveries\Outbox;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Exceptions\DomainTransitionException;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MerchantQuestion;

/**
 * A person of the shop answers a question the AI could not. The answer goes to the customer as a message of that
 * person. It is no takeover: the chat stays with the AI and no wait of a handover ends.
 */
final class QuestionAnswers
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly InboxAccess $access,
        private readonly Outbox $outbox,
        private readonly DeliveryCheck $check,
        private readonly MerchantQuestions $questions,
    ) {}

    public function answer(int $tenantId, int $shopId, int $conversationId, int $questionId, string $answer, int $actorUserId): MerchantQuestion
    {
        $answer = trim($answer);
        if ($answer === '') {
            throw new DomainTransitionException('The answer cannot be empty.', 422);
        }

        return $this->transaction->run(function () use ($tenantId, $shopId, $conversationId, $questionId, $answer, $actorUserId): MerchantQuestion {
            $chat = $this->access->lock($tenantId, $shopId, $conversationId, $actorUserId);
            $question = MerchantQuestion::query()->where('tenant_id', $tenantId)->where('conversation_id', $chat->id)
                ->whereKey($questionId)->lockForUpdate()->firstOrFail();

            if ($question->state !== MerchantQuestion::OPEN) {
                return $this->repeated($question, $answer, $actorUserId);
            }
            $this->save($chat, $question, $answer, $actorUserId);

            return $question;
        });
    }

    /** The same request again changes and sends nothing. */
    private function repeated(MerchantQuestion $question, string $answer, int $actorUserId): MerchantQuestion
    {
        if ((int) $question->answered_by_user_id === $actorUserId && $question->answer === $answer) {
            return $question;
        }
        $name = $question->answeredBy?->name ?? 'Somebody';

        throw new DomainTransitionException("{$name} has already answered this question. Your answer was not sent.", 422);
    }

    private function save(Conversation $chat, MerchantQuestion $question, string $answer, int $actorUserId): void
    {
        $notSent = $question->interrupted_by ?? match (true) {
            $chat->inbox_status === InboxStatus::Closed->value => 'chat_closed',
            $chat->handling_mode !== HandlingMode::Ai->value => 'human_takeover',
            default => $this->check->channelRefusalFor($chat, $chat->channel),
        };
        $question->update([
            'state' => MerchantQuestion::ANSWERED, 'answer' => $answer, 'answered_by_user_id' => $actorUserId,
            'answered_at' => now(), 'not_sent_reason' => $notSent,
        ]);
        // The chat first: when the answer is skipped at once, the chat says why it waits.
        if ($chat->waiting_reason === 'question_open' && ! $this->questions->hasOpen($chat)) {
            $status = $notSent === null ? InboxStatus::WaitingCustomer : InboxStatus::Open;
            $chat->update(['inbox_status' => $status->value, 'waiting_reason' => null]);
        }
        $messageId = $notSent !== null ? null : (int) $this->outbox->add($chat, MessageOrigin::Member, $answer, [
            'client_message_id' => "answer:{$question->id}",
            'answers_question_id' => $question->id,
            'metadata' => ['sent_by_user_id' => $actorUserId],
        ])->id;

        AuditLog::record(new AuditEntry(
            tenantId: (int) $chat->tenant_id,
            event: 'conversation.question_answered',
            subjectType: 'conversation',
            subjectId: (int) $chat->id,
            actorUserId: $actorUserId,
            shopId: (int) $chat->shop_id,
            metadata: ['question_id' => (int) $question->id, 'message_id' => $messageId, 'not_sent' => $notSent],
        ));
    }
}
