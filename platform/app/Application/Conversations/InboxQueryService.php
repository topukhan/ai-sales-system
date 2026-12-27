<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Database\Eloquent\Builder;

final class InboxQueryService
{
    /**
     * D3 minimal scoped inbox listing: returns ONLY handoff indicator, unanswered handoff count,
     * takeover status, timeout/apology status, and paginated minimal conversation summaries.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listConversations(int $tenantId, int $shopId, array $filters, int $actorUserId, int $perPage = 20): array
    {
        $perPage = max(1, min(50, $perPage));

        $query = Conversation::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->with([
                'channel:id,type,name',
                'customer:id,display_name,normalized_phone',
                'channelIdentity:id,external_user_id',
                'handoffEpisodes' => fn ($q) => $q->whereNull('resolved_at')->orderByDesc('id'),
            ]);

        $this->applyFilters($query, $filters, $actorUserId);

        $paginator = $query
            ->orderByRaw('COALESCE(last_customer_message_at, updated_at) DESC')
            ->orderByDesc('id')
            ->paginate($perPage);

        $unansweredHandoffCount = Conversation::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('handling_mode', 'human')
            ->where('inbox_status', '!=', 'closed')
            ->whereHas('handoffEpisodes', fn (Builder $q) => $q->whereNull('resolved_at')->whereNull('first_human_reply_at'))
            ->count();

        $items = [];
        foreach ($paginator->items() as $conversation) {
            $items[] = $this->formatSummary($conversation);
        }

        return [
            'unanswered_handoff_count' => $unansweredHandoffCount,
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function getConversationDetail(int $tenantId, int $shopId, int $conversationId, int $messageLimit = 50, ?int $beforeMessageId = null): array
    {
        $messageLimit = max(1, min(100, $messageLimit));

        $conversation = Conversation::query()
            ->where('id', $conversationId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->with([
                'channel:id,type,name',
                'customer:id,display_name,normalized_phone',
                'channelIdentity:id,external_user_id',
                'handoffEpisodes' => fn ($q) => $q->whereNull('resolved_at')->orderByDesc('id'),
            ])
            ->firstOrFail();

        $msgQuery = Message::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id');

        if ($beforeMessageId !== null && $beforeMessageId > 0) {
            $msgQuery->where('id', '<', $beforeMessageId);
        }

        $rows = $msgQuery->limit($messageLimit + 1)->get();
        $hasMore = $rows->count() > $messageLimit;
        $slice = $rows->take($messageLimit)->reverse()->values();
        $nextBeforeId = $hasMore && $slice->isNotEmpty() ? (int) $slice->first()->id : null;

        return [
            'conversation' => $this->formatSummary($conversation),
            'messages' => $slice->map(fn (Message $m): array => [
                'id' => (int) $m->id,
                'role' => (string) $m->role,
                'body' => (string) $m->body,
                'delivery_status' => (string) $m->delivery_status,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->all(),
            'history_meta' => [
                'has_more' => $hasMore,
                'next_before_id' => $nextBeforeId,
            ],
            'authorized_assignees' => $this->listAuthorizedAssignees($tenantId, $shopId),
        ];
    }

    /** @param Builder<Conversation> $query @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, array $filters, int $actorUserId): void
    {
        $status = is_string($filters['status'] ?? null) ? strtolower(trim($filters['status'])) : '';
        match ($status) {
            'open' => $query->where('inbox_status', '!=', 'closed'),
            'human' => $query->where('handling_mode', 'human')->where('inbox_status', '!=', 'closed'),
            'closed' => $query->where('inbox_status', 'closed'),
            'waiting_merchant', 'waiting_customer' => $query->where('inbox_status', $status),
            default => null,
        };

        $mode = is_string($filters['handling_mode'] ?? null) ? strtolower(trim($filters['handling_mode'])) : '';
        if (in_array($mode, ['ai', 'human'], true)) {
            $query->where('handling_mode', $mode);
        }

        $assignee = $filters['assigned_user_id'] ?? null;
        if ($assignee === 'me') {
            $query->where('assigned_user_id', $actorUserId);
        } elseif ($assignee === 'unassigned') {
            $query->whereNull('assigned_user_id');
        } elseif (is_scalar($assignee) && ctype_digit((string) $assignee)) {
            $query->where('assigned_user_id', (int) $assignee);
        }
    }

    /** @return array<string, mixed> */
    private function formatSummary(Conversation $conversation): array
    {
        /** @var HandoffEpisode|null $activeEpisode */
        $activeEpisode = $conversation->handoffEpisodes->first();

        return [
            'id' => (int) $conversation->id,
            'shop_id' => (int) $conversation->shop_id,
            'channel_type' => (string) ($conversation->channel?->type ?? 'website'),
            'customer_label' => (string) ($conversation->customer?->display_name
                ?? $conversation->customer?->normalized_phone
                ?? $conversation->channelIdentity?->external_user_id
                ?? "Customer #{$conversation->id}"),
            'inbox_status' => (string) $conversation->inbox_status,
            'handling_mode' => (string) $conversation->handling_mode,
            'conversation_mode' => (string) $conversation->conversation_mode,
            'assigned_user_id' => $conversation->assigned_user_id !== null ? (int) $conversation->assigned_user_id : null,
            'takeover_status' => $this->resolveTakeoverStatus($conversation, $activeEpisode),
            'timeout_apology_status' => $this->resolveTimeoutApologyStatus($activeEpisode),
            'last_customer_message_at' => $conversation->last_customer_message_at?->toIso8601String(),
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }

    private function resolveTakeoverStatus(Conversation $conversation, ?HandoffEpisode $episode): string
    {
        if ($conversation->inbox_status === 'closed') {
            return 'closed';
        }
        if ($conversation->handling_mode !== 'human') {
            return 'ai_active';
        }
        if ($episode?->first_human_reply_at !== null) {
            return 'human_replied';
        }

        return $conversation->assigned_user_id !== null ? 'assigned_waiting' : 'unassigned_waiting';
    }

    private function resolveTimeoutApologyStatus(?HandoffEpisode $episode): string
    {
        if ($episode === null || $episode->timeout_at === null) {
            return 'disabled';
        }
        if ($episode->first_human_reply_at !== null) {
            return 'human_replied';
        }
        if ($episode->apology_sent_at !== null) {
            return 'apology_sent';
        }

        return 'pending';
    }

    /** @return list<array{user_id: int, name: string, role: string}> */
    private function listAuthorizedAssignees(int $tenantId, int $shopId): array
    {
        $memberships = TenantMembership::query()
            ->where('tenant_id', $tenantId)
            ->where(function (Builder $q) use ($tenantId, $shopId): void {
                $q->where('scope_type', ScopeType::Tenant->value)
                    ->orWhereHas('shopScopes', fn (Builder $sq) => $sq->where('tenant_id', $tenantId)->where('shop_id', $shopId));
            })
            ->with('user:id,name')
            ->orderBy('id')
            ->get();

        return $memberships->map(fn (TenantMembership $m): array => [
            'user_id' => (int) $m->user_id,
            'name' => (string) ($m->user?->name ?? "Member #{$m->user_id}"),
            'role' => (string) $m->role,
        ])->values()->all();
    }
}
