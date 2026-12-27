<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Contracts\InboundAutomationDispatcher;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Default M2.5 guarded dispatcher seam (replaced/delegated by M2.7 AI orchestrator).
 * Enforces P02 / ADR 0007 pre-send recheck under lockForUpdate so HUMAN or CLOSED
 * conversations can NEVER trigger automated sending even under in-flight takeover races.
 */
final class GuardedAutomationDispatcher implements InboundAutomationDispatcher
{
    public function dispatchForInboundMessage(int $tenantId, int $shopId, int $conversationId, int $messageId): void
    {
        DB::transaction(function () use ($tenantId, $shopId, $conversationId, $messageId): void {
            $conversation = Conversation::query()
                ->where('id', $conversationId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->first();

            if ($conversation === null) {
                return;
            }

            if ($conversation->inbox_status === 'closed') {
                AuditLog::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'actor_type' => 'system',
                    'event' => 'ai.reply_blocked_closed',
                    'subject_type' => 'conversation',
                    'subject_id' => $conversation->id,
                    'metadata' => ['message_id' => $messageId],
                ]);

                return;
            }

            if ($conversation->handling_mode !== 'ai') {
                AuditLog::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'actor_type' => 'system',
                    'event' => 'ai.reply_blocked_human',
                    'subject_type' => 'conversation',
                    'subject_id' => $conversation->id,
                    'metadata' => ['message_id' => $messageId, 'handling_mode' => $conversation->handling_mode],
                ]);

                return;
            }

            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => 'system',
                'event' => 'ai.dispatch_eligible',
                'subject_type' => 'conversation',
                'subject_id' => $conversation->id,
                'metadata' => ['message_id' => $messageId],
            ]);
        });
    }
}
