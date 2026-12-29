<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Audit\AuditedTransaction;
use App\Application\Conversations\Turns\TurnQueue;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Message;

/** "Try again" in the inbox: the AI reads what is still unanswered. Pressing it twice answers once. */
final class TurnRetry
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly InboxAccess $access,
        private readonly TurnQueue $queue,
    ) {}

    /** @return bool False when there is nothing to do, or somebody is at it already. */
    public function retry(int $tenantId, int $shopId, int $conversationId, int $actorUserId): bool
    {
        return $this->transaction->run(function () use ($tenantId, $shopId, $conversationId, $actorUserId): bool {
            $chat = $this->access->lock($tenantId, $shopId, $conversationId, $actorUserId);
            if ($chat->inbox_status === InboxStatus::Closed->value || $chat->handling_mode !== HandlingMode::Ai->value) {
                return false;
            }
            $isClaimed = $chat->turn_claimed_until?->isFuture() ?? false;
            $isUnanswered = Message::customerWroteAfter($chat, (int) $chat->answered_through_message_id);
            if ($isClaimed || ! $isUnanswered) {
                return false;
            }

            $this->queue->mark($chat);
            $chat->update(['reply_due_at' => now()]);
            AuditLog::record(new AuditEntry(
                tenantId: $tenantId, event: 'conversation.reply_retried', subjectType: 'conversation',
                subjectId: (int) $chat->id, actorUserId: $actorUserId, shopId: $shopId, metadata: [],
            ));
            // After the commit, so that the job finds the mark.
            $this->queue->pushAfterCommit($chat);

            return true;
        });
    }
}
