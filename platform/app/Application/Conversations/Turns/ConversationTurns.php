<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Application\Conversations\ConversationAudit;
use App\Application\Conversations\HandoffOpener;
use App\Application\Messaging\MessagingSettings;
use App\Application\Messaging\WorkFailed;
use App\Application\Tenancy\TenantLock;
use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Answers a chat once the customer has been quiet: claim the turn, prepare the reply without any lock, then check
 * again and commit. The claim ends by itself, so a turn whose process died is taken over.
 */
final class ConversationTurns
{
    public function __construct(
        private readonly TurnResponder $responder,
        private readonly TurnReader $reader,
        private readonly TurnCommit $commit,
        private readonly HandoffOpener $handoffs,
        private readonly TurnQueue $queue,
        private readonly TenantLock $tenantLock,
        private readonly MessagingSettings $settings,
    ) {}

    /** @return string What happened, for tests and the command line. */
    public function answer(int $conversationId): string
    {
        $claim = (string) Str::uuid();
        $turn = $this->locked($conversationId, fn (Conversation $conversation): Turn|string => $this->claim($conversation, $claim));
        if (is_string($turn)) {
            return $turn;
        }

        try {
            $result = $this->responder->respond($turn);
            [$outcome, $conversation] = $this->locked($conversationId, fn (Conversation $locked): array => [$this->finish($locked, $claim, $turn, $result), $locked]);
        } catch (Throwable $e) {
            report(WorkFailed::during("Preparing a reply for conversation {$conversationId}", $e));

            return $this->locked($conversationId, fn (Conversation $locked): string => $this->tryAgainLater($locked, $claim));
        }

        if ($outcome === 'superseded') {
            $this->queue->push($conversation);
        }

        return $outcome;
    }

    /** After the last attempt the merchant has to know. The chat stays open for the AI: the next message starts anew. */
    public function giveUp(int $conversationId): void
    {
        $this->locked($conversationId, function (Conversation $conversation): string {
            if ($conversation->needs_reply_since === null || $conversation->turn_attempts < $this->settings->maxAttempts() || $this->isClaimed($conversation)) {
                return 'not_due';
            }

            return $this->leaveWaiting($conversation, 'reply_failed');
        });
    }

    private function claim(Conversation $conversation, string $claim): Turn|string
    {
        if ($conversation->needs_reply_since === null) {
            return 'nothing_to_answer';
        }
        if ($conversation->inbox_status === InboxStatus::Closed->value || $conversation->handling_mode !== HandlingMode::Ai->value) {
            $isClosed = $conversation->inbox_status === InboxStatus::Closed->value;
            $conversation->update(TurnQueue::none());
            ConversationAudit::write($conversation, $isClosed ? 'ai.reply_blocked_closed' : 'ai.reply_blocked_human');

            return $isClosed ? 'blocked_closed' : 'blocked_human';
        }
        if ($this->isClaimed($conversation) || $conversation->reply_due_at->isFuture() || $conversation->turn_attempts >= $this->settings->maxAttempts()) {
            return 'not_due';
        }

        $turn = $this->reader->read($conversation);
        $until = now()->addSeconds($this->settings->claimSeconds());
        $conversation->update($turn === null ? TurnQueue::none() : [
            'turn_claim' => $claim,
            'turn_claimed_until' => $until,
            'turn_attempts' => $conversation->turn_attempts + 1,
            'turn_next_check_at' => $until,
        ]);

        return $turn ?? 'nothing_to_answer';
    }

    private function finish(Conversation $conversation, string $claim, Turn $turn, TurnResult $result): string
    {
        $refusal = $this->commit->refusal($conversation, $claim, $turn);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($result->replyText !== null) {
            return $this->commit->saveReply($conversation, $turn, $result);
        }
        if ($result->handoffReason === null) {
            return $this->leaveWaiting($conversation, 'auto_reply_off');
        }

        $this->handoffs->open($conversation, $result->handoffReason, 'ai');
        ConversationAudit::write($conversation, $result->handoffEvent, ['reason' => $result->handoffReason]);

        return "handoff_{$result->handoffReason}";
    }

    private function leaveWaiting(Conversation $conversation, string $reason): string
    {
        $conversation->update([...TurnQueue::none(), 'inbox_status' => InboxStatus::WaitingMerchant->value, 'waiting_reason' => $reason]);
        ConversationAudit::write($conversation, 'conversation.waiting_for_person', ['reason' => $reason]);

        return "waiting_{$reason}";
    }

    private function tryAgainLater(Conversation $conversation, string $claim): string
    {
        if ($conversation->turn_claim !== $claim) {
            return 'claim_lost';
        }
        if ($conversation->turn_attempts >= $this->settings->maxAttempts()) {
            return $this->leaveWaiting($conversation, 'reply_failed');
        }
        $conversation->update([
            'turn_claim' => null,
            'turn_claimed_until' => null,
            'turn_next_check_at' => now()->addSeconds($this->settings->retryDelaySeconds(max(1, $conversation->turn_attempts))),
        ]);

        return 'failed';
    }

    private function isClaimed(Conversation $conversation): bool
    {
        return $conversation->turn_claimed_until?->isFuture() ?? false;
    }

    /**
     * @template T
     *
     * @param  Closure(Conversation): T  $work
     * @return T
     */
    private function locked(int $conversationId, Closure $work): mixed
    {
        // Unlocked, but the tenant of a conversation never changes. The tenant lock comes before the chat's.
        $tenantId = (int) Conversation::query()->whereKey($conversationId)->valueOrFail('tenant_id');

        return DB::transaction(function () use ($tenantId, $conversationId, $work): mixed {
            $this->tenantLock->shared($tenantId);

            return $work(Conversation::query()->whereKey($conversationId)->where('tenant_id', $tenantId)->lockForUpdate()->firstOrFail());
        }, 3);
    }
}
