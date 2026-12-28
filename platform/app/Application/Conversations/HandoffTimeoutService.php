<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Tenancy\TenantLock;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Contracts\OutboundReplySender;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Enforces P03 / ADR 0007 §3.3:
 * - Saves at most ONE idempotent timeout apology per HandoffEpisode using unique client_message_id.
 *   apology_sent_at stays empty, because saving is not sending.
 * - NEVER switches handling_mode from HUMAN back to AI.
 */
final class HandoffTimeoutService
{
    public const APOLOGY_TEXT = 'Thank you for your patience. Our team is reviewing your message and will reply shortly.';

    public function __construct(private readonly OutboundReplySender $replySender, private readonly TenantLock $tenantLock) {}

    public function processEpisode(int $tenantId, int $shopId, int $episodeRowId): string
    {
        $row = HandoffEpisode::query()->where('id', $episodeRowId)->where('tenant_id', $tenantId)->where('shop_id', $shopId);
        // The chat of an episode never changes, so it can be read before the locks.
        $conversationId = (clone $row)->value('conversation_id');

        return DB::transaction(function () use ($tenantId, $shopId, $row, $conversationId): string {
            // The same order as everywhere: the tenant, the chat, then what belongs to it.
            $this->tenantLock->shared($tenantId);
            $conversation = Conversation::query()
                ->where('id', $conversationId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->first();
            $episode = (clone $row)->lockForUpdate()->first();

            if ($episode === null || $episode->resolved_at !== null || $episode->first_human_reply_at !== null || $episode->apology_sent_at !== null) {
                return 'skipped_not_eligible';
            }

            if ($episode->timeout_at === null || $episode->timeout_at->gt(now())) {
                return 'skipped_not_due';
            }

            if ($conversation === null || $conversation->handling_mode !== HandlingMode::Human->value || $conversation->inbox_status === InboxStatus::Closed->value) {
                return 'skipped_conversation_state';
            }

            $dedupKey = "handoff_apology:{$conversation->id}:{$episode->episode_id}";

            try {
                $message = Message::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'conversation_id' => $conversation->id,
                    'channel_id' => $conversation->channel_id,
                    'role' => 'system',
                    'body' => self::APOLOGY_TEXT,
                    'client_message_id' => $dedupKey,
                    'delivery_status' => 'pending',
                    'metadata' => ['episode_id' => $episode->episode_id, 'kind' => 'handoff_apology'],
                ]);
            } catch (UniqueConstraintViolationException) {
                return 'skipped_duplicate';
            }

            $conversation->loadMissing('channel');
            $deliveryStatus = $this->replySender->deliverManualReply($conversation, $message);
            $message->update(['delivery_status' => $deliveryStatus]);

            $auditEvent = $deliveryStatus === 'skipped_window_expired'
                ? 'handoff.apology_skipped_window'
                : 'handoff.apology_saved';

            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => 'system',
                'event' => $auditEvent,
                'subject_type' => 'conversation',
                'subject_id' => $conversation->id,
                'metadata' => ['episode_id' => $episode->episode_id, 'delivery_status' => $deliveryStatus],
            ]);

            return $deliveryStatus === 'skipped_window_expired' ? 'apology_skipped_window' : 'apology_saved';
        });
    }
}
