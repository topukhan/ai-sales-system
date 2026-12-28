<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Audit\AuditedTransaction;
use App\Application\Tenancy\TenantContextResolver;
use App\Application\Tenancy\TenantLock;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Contracts\OutboundReplySender;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Exceptions\DomainTransitionException;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Support\Str;

final class InboxActionService
{
    public function __construct(
        private readonly OutboundReplySender $replySender,
        private readonly AuditedTransaction $transaction,
        private readonly TenantLock $tenantLock,
        private readonly TenantContextResolver $contexts,
    ) {}

    public function assign(int $tenantId, int $shopId, int $conversationId, ?int $targetUserId, int $actorUserId): Conversation
    {
        return $this->transaction->run(function () use ($tenantId, $shopId, $conversationId, $targetUserId, $actorUserId): Conversation {
            $conversation = $this->lockConversation($tenantId, $shopId, $conversationId);

            if ($targetUserId !== null && ! $this->isAuthorizedShopMember($tenantId, $shopId, $targetUserId)) {
                $this->reject($conversation, $actorUserId, 'unauthorized_assignee', 'Assignee is not authorized for this shop.', [
                    'target_user_id' => $targetUserId,
                ]);
            }

            $conversation->update(['assigned_user_id' => $targetUserId]);

            $this->audit($tenantId, $shopId, $actorUserId, 'conversation.assigned', $conversation->id, [
                'assigned_user_id' => $targetUserId,
            ]);

            return $conversation->fresh();
        });
    }

    public function updateStatus(int $tenantId, int $shopId, int $conversationId, string $targetStatus, int $actorUserId): Conversation
    {
        $normalized = strtolower(trim($targetStatus));

        return $this->transaction->run(function () use ($tenantId, $shopId, $conversationId, $normalized, $actorUserId): Conversation {
            $conversation = $this->lockConversation($tenantId, $shopId, $conversationId);

            return match ($normalized) {
                'human' => $this->transitionToHuman($conversation, $actorUserId),
                'open', 'ai' => $this->transitionToOpenOrAi($conversation, $actorUserId),
                'closed' => $this->transitionToClosed($conversation, $actorUserId),
                default => $this->reject($conversation, $actorUserId, 'invalid_status', "Unsupported status transition [{$normalized}]."),
            };
        });
    }

    public function sendManualReply(
        int $tenantId,
        int $shopId,
        int $conversationId,
        string $body,
        int $actorUserId,
        ?string $clientMessageId = null,
    ): Message {
        $trimmed = trim($body);
        if ($trimmed === '') {
            throw new DomainTransitionException('Reply body cannot be empty.', 422);
        }

        return $this->transaction->run(function () use ($tenantId, $shopId, $conversationId, $trimmed, $actorUserId, $clientMessageId): Message {
            // Pre-send recheck under lockForUpdate: enforces CLOSED & HUMAN restrictions atomically.
            $conversation = $this->lockConversation($tenantId, $shopId, $conversationId);

            if ($conversation->inbox_status === InboxStatus::Closed->value) {
                $this->reject($conversation, $actorUserId, 'reply_on_closed', 'Cannot reply to a closed conversation.');
            }

            if ($conversation->handling_mode !== HandlingMode::Human->value) {
                $this->reject($conversation, $actorUserId, 'reply_requires_human_mode', 'Switch conversation to HUMAN mode before sending a manual reply.');
            }

            if ($clientMessageId !== null && $clientMessageId !== '') {
                $existing = Message::query()
                    ->where('tenant_id', $tenantId)
                    ->where('shop_id', $shopId)
                    ->where('conversation_id', $conversation->id)
                    ->where('client_message_id', $clientMessageId)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $message = Message::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'conversation_id' => $conversation->id,
                'channel_id' => $conversation->channel_id,
                'role' => 'merchant',
                'body' => $trimmed,
                'client_message_id' => $clientMessageId !== '' ? $clientMessageId : null,
                'delivery_status' => 'pending',
                'metadata' => ['sent_by_user_id' => $actorUserId],
            ]);

            $conversation->loadMissing('channel');
            $deliveryStatus = $this->replySender->deliverManualReply($conversation, $message);
            $message->update(['delivery_status' => $deliveryStatus]);

            $conversation->update(['inbox_status' => InboxStatus::WaitingCustomer->value]);

            $openEpisode = HandoffEpisode::query()
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->where('conversation_id', $conversation->id)
                ->whereNull('resolved_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($openEpisode !== null && $openEpisode->first_human_reply_at === null) {
                $openEpisode->update(['first_human_reply_at' => now()]);
            }

            $this->audit($tenantId, $shopId, $actorUserId, 'conversation.manual_reply', $conversation->id, [
                'message_id' => (int) $message->id,
                'delivery_status' => $deliveryStatus,
            ]);

            return $message->fresh();
        }, attempts: 1);
    }

    private function transitionToHuman(Conversation $conversation, int $actorUserId): Conversation
    {
        if ($conversation->inbox_status === InboxStatus::Closed->value) {
            $this->reject($conversation, $actorUserId, 'human_on_closed', 'Reopen closed conversation before switching to HUMAN mode.');
        }

        $conversation->update([
            'handling_mode' => HandlingMode::Human->value,
            'conversation_mode' => 'handoff',
            'inbox_status' => InboxStatus::WaitingMerchant->value,
        ]);

        $hasOpenEpisode = HandoffEpisode::query()
            ->where('tenant_id', $conversation->tenant_id)
            ->where('shop_id', $conversation->shop_id)
            ->where('conversation_id', $conversation->id)
            ->whereNull('resolved_at')
            ->exists();

        if (! $hasOpenEpisode) {
            $timeoutMinutes = ShopPolicy::query()
                ->where('tenant_id', $conversation->tenant_id)
                ->where('shop_id', $conversation->shop_id)
                ->value('handoff_timeout_minutes');

            HandoffEpisode::query()->create([
                'tenant_id' => $conversation->tenant_id,
                'shop_id' => $conversation->shop_id,
                'conversation_id' => $conversation->id,
                'episode_id' => (string) Str::uuid(),
                'reason' => 'manual_takeover',
                'triggered_by' => 'merchant',
                'started_at' => now(),
                'timeout_at' => $timeoutMinutes !== null && (int) $timeoutMinutes > 0
                    ? now()->addMinutes((int) $timeoutMinutes)
                    : null,
            ]);
        }

        $this->audit((int) $conversation->tenant_id, (int) $conversation->shop_id, $actorUserId, 'handoff.mode_toggled', (int) $conversation->id, [
            'handling_mode' => HandlingMode::Human->value,
        ]);

        return $conversation->fresh();
    }

    private function transitionToOpenOrAi(Conversation $conversation, int $actorUserId): Conversation
    {
        $wasClosed = $conversation->inbox_status === InboxStatus::Closed->value;

        HandoffEpisode::query()
            ->where('tenant_id', $conversation->tenant_id)
            ->where('shop_id', $conversation->shop_id)
            ->where('conversation_id', $conversation->id)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);

        $conversation->update([
            'handling_mode' => HandlingMode::Ai->value,
            'conversation_mode' => 'browsing',
            'inbox_status' => InboxStatus::Open->value,
        ]);

        $this->audit(
            (int) $conversation->tenant_id,
            (int) $conversation->shop_id,
            $actorUserId,
            $wasClosed ? 'conversation.reopened' : 'handoff.mode_toggled',
            (int) $conversation->id,
            ['handling_mode' => HandlingMode::Ai->value, 'inbox_status' => InboxStatus::Open->value],
        );

        return $conversation->fresh();
    }

    private function transitionToClosed(Conversation $conversation, int $actorUserId): Conversation
    {
        if ($conversation->inbox_status === InboxStatus::Closed->value) {
            $this->reject($conversation, $actorUserId, 'already_closed', 'Conversation is already closed.');
        }

        HandoffEpisode::query()
            ->where('tenant_id', $conversation->tenant_id)
            ->where('shop_id', $conversation->shop_id)
            ->where('conversation_id', $conversation->id)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);

        $conversation->update(['inbox_status' => InboxStatus::Closed->value]);

        $this->audit((int) $conversation->tenant_id, (int) $conversation->shop_id, $actorUserId, 'conversation.closed', (int) $conversation->id, [
            'inbox_status' => InboxStatus::Closed->value,
        ]);

        return $conversation->fresh();
    }

    /** The tenant lock comes first, so the team cannot change until this conversation is done. */
    private function lockConversation(int $tenantId, int $shopId, int $conversationId): Conversation
    {
        $this->tenantLock->shared($tenantId);

        return Conversation::query()
            ->where('id', $conversationId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function isAuthorizedShopMember(int $tenantId, int $shopId, int $userId): bool
    {
        return $this->contexts->resolve($tenantId, $userId)?->canAccessShop($shopId) ?? false;
    }

    /** @param  array<string, mixed>  $facts */
    private function reject(Conversation $conversation, int $actorUserId, string $reason, string $message, array $facts = []): never
    {
        throw new DomainTransitionException($message, 422, $this->entry(
            (int) $conversation->tenant_id,
            (int) $conversation->shop_id,
            $actorUserId,
            'conversation.transition_rejected',
            (int) $conversation->id,
            ['reason' => $reason, ...$facts],
        ));
    }

    /** @param  array<string, mixed>  $metadata */
    private function audit(int $tenantId, int $shopId, int $actorUserId, string $event, int $conversationId, array $metadata): void
    {
        AuditLog::record($this->entry($tenantId, $shopId, $actorUserId, $event, $conversationId, $metadata));
    }

    /** @param  array<string, mixed>  $metadata */
    private function entry(int $tenantId, int $shopId, int $actorUserId, string $event, int $conversationId, array $metadata): AuditEntry
    {
        return new AuditEntry(
            tenantId: $tenantId,
            event: $event,
            subjectType: 'conversation',
            subjectId: $conversationId,
            actorUserId: $actorUserId,
            shopId: $shopId,
            metadata: $metadata,
        );
    }
}
