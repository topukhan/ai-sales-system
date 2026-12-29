<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Channels\ConnectionText;
use App\Application\Deliveries\DeliveryText;
use App\Application\Messaging\Heartbeats;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

final class InboxQueryService
{
    public function __construct(private readonly Heartbeats $heartbeats) {}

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
            ->with(ChatSummary::relations());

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

        return [
            'unanswered_handoff_count' => $unansweredHandoffCount,
            // Every attempt failed. The customer wrote, but it is in no chat: look at the channel itself.
            'unprocessed_messages' => WebhookEvent::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
                ->where('status', WebhookEvent::FAILED_PERMANENT)->whereNotNull('content_stored_at')->whereIn('kind', [EventKind::Message, EventKind::Postback])->count(),
            'server_problems' => $this->heartbeats->problems(),
            'channel_problems' => $this->channelProblems($tenantId, $shopId),
            'data' => ChatSummary::all($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /** @return list<string> Channels that worked and stopped. Their messages wait. */
    private function channelProblems(int $tenantId, int $shopId): array
    {
        return Channel::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('connection', ChannelConnection::NeedsReconnect)
            ->orderBy('id')->get()->map(static fn (Channel $channel): string => "{$channel->name}: reconnect needed. ".ConnectionText::problem($channel))->all();
    }

    /** @return array<string, mixed> */
    public function getConversationDetail(int $tenantId, int $shopId, int $conversationId, int $messageLimit = 50, ?int $beforeMessageId = null): array
    {
        $messageLimit = max(1, min(100, $messageLimit));

        $conversation = Conversation::query()
            ->where('id', $conversationId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->with(ChatSummary::relations())
            ->firstOrFail();

        $msgQuery = Message::query()->with('delivery')
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('sent_at_ms')
            ->orderByDesc('id');

        if ($beforeMessageId !== null && $beforeMessageId > 0) {
            $before = Message::query()->where('conversation_id', $conversation->id)->findOrFail($beforeMessageId, ['id', 'sent_at_ms']);
            $msgQuery->where(fn (Builder $older): Builder => $older->where('sent_at_ms', '<', $before->sent_at_ms)
                ->orWhere(fn (Builder $same): Builder => $same->where('sent_at_ms', $before->sent_at_ms)->where('id', '<', $before->id)));
        }

        $rows = $msgQuery->limit($messageLimit + 1)->get();
        $hasMore = $rows->count() > $messageLimit;
        $slice = $rows->take($messageLimit)->reverse()->values();
        $nextBeforeId = $hasMore && $slice->isNotEmpty() ? (int) $slice->first()->id : null;

        $claims = OrderPaymentSubmission::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->whereIn('message_id', $slice->pluck('id'))->get()->keyBy('message_id');

        return [
            'conversation' => [...ChatSummary::all(new Collection([$conversation]))[0], 'ad_reference' => $this->adReference($conversation)],
            'messages' => $slice->map(fn (Message $m): array => [
                'claim' => $this->claim($claims->get($m->id)),
                'id' => (int) $m->id,
                'role' => (string) $m->role,
                'body' => (string) $m->body,
                // Only what it is. Where it is came from outside and is not given to a browser.
                'attachments' => array_map(static fn (array $attachment): array => ['type' => $attachment['type']], $m->attachments ?? []),
                'delivery' => $m->delivery === null ? null : DeliveryText::of($m->delivery, $conversation->channel),
                'created_at' => Carbon::createFromTimestampMsUTC($m->sent_at_ms)->toIso8601String(),
            ])->all(),
            'history_meta' => [
                'has_more' => $hasMore,
                'next_before_id' => $nextBeforeId,
            ],
            'authorized_assignees' => $this->listAuthorizedAssignees($tenantId, $shopId),
            'questions' => QuestionView::all($conversation),
        ];
    }

    /** @return ?array{id: int, order_id: ?int, status: string, picture: ?string} */
    private function claim(?OrderPaymentSubmission $claim): ?array
    {
        return $claim === null ? null
            : ['id' => (int) $claim->id, 'order_id' => $claim->order_id, 'status' => $claim->status, 'picture' => $claim->image_state];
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

    /** @return ?array{source: ?string, ad_id: ?string, title: ?string, ref: ?string} The advertisement or link the customer came from last. */
    private function adReference(Conversation $conversation): ?array
    {
        $ad = $conversation->adAttributions()->latest('id')->first();

        return $ad === null ? null : [
            'source' => $ad->source,
            'ad_id' => $ad->ad_id,
            'title' => $ad->referral_payload['title'] ?? null,
            'ref' => $ad->referral_payload['ref'] ?? null,
        ];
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
