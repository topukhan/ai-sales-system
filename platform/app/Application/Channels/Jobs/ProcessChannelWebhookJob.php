<?php

declare(strict_types=1);

namespace App\Application\Channels\Jobs;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Contracts\InboundAutomationDispatcher;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\JobTenantContext;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use App\Domain\Tenancy\Jobs\TenantAwareJob;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessChannelWebhookJob implements ShouldQueue, TenantAwareJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [5, 15, 60];

    public function __construct(
        public readonly int $tenantId,
        public readonly int $shopId,
        public readonly int $channelId,
        public readonly int $webhookEventId,
        public readonly string $externalEventId,
        public readonly string $externalUserId,
        public readonly string $body,
        public readonly ?string $occurredAtIso,
        public readonly string $correlationId,
    ) {}

    public function jobTenantContext(): JobTenantContext
    {
        return new JobTenantContext(
            tenantId: $this->tenantId,
            shopId: $this->shopId,
            source: 'webhook.channel',
            correlationId: $this->correlationId,
            targetTable: 'webhook_events',
            targetEntityId: $this->webhookEventId,
        );
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new EnsureJobTenantContext(app(ContextStore::class))];
    }

    public function handle(InboundAutomationDispatcher $automation): void
    {
        $dispatchTarget = DB::transaction(function (): ?array {
            $event = WebhookEvent::query()
                ->where('id', $this->webhookEventId)
                ->where('tenant_id', $this->tenantId)
                ->where('shop_id', $this->shopId)
                ->lockForUpdate()
                ->first();

            if ($event === null || in_array($event->status, ['processed', 'ignored_duplicate'], true)) {
                return null;
            }

            $identity = $this->resolveChannelIdentity();
            $conversation = $this->resolveConversation($identity->id);
            $occurredAt = $this->occurredAtIso !== null ? CarbonImmutable::parse($this->occurredAtIso)->utc() : null;
            $outOfOrder = false;

            if ($occurredAt !== null && $conversation->last_customer_message_at !== null && $occurredAt->lt($conversation->last_customer_message_at)) {
                $outOfOrder = true;
            } else {
                $conversation->update(['last_customer_message_at' => $occurredAt ?? now()]);
            }

            try {
                $message = Message::query()->create([
                    'tenant_id' => $this->tenantId,
                    'shop_id' => $this->shopId,
                    'conversation_id' => $conversation->id,
                    'channel_id' => $this->channelId,
                    'role' => 'customer',
                    'body' => $this->body,
                    'channel_message_id' => $this->externalEventId,
                    'delivery_status' => 'received',
                    'metadata' => ['out_of_order' => $outOfOrder, 'webhook_event_id' => $event->id],
                ]);
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    $event->update(['status' => 'ignored_duplicate', 'processed_at' => now()]);

                    return null;
                }
                throw $e;
            }

            $event->update(['status' => 'processed', 'processed_at' => now()]);

            if ($conversation->inbox_status === 'closed') {
                $this->auditBlocked($conversation->id, $message->id, 'ai.reply_blocked_closed', ['inbox_status' => 'closed']);

                return null;
            }

            if ($conversation->handling_mode !== 'ai') {
                $this->auditBlocked($conversation->id, $message->id, 'ai.reply_blocked_human', ['handling_mode' => $conversation->handling_mode]);

                return null;
            }

            return ['conversation_id' => (int) $conversation->id, 'message_id' => (int) $message->id];
        });

        if ($dispatchTarget !== null) {
            $automation->dispatchForInboundMessage(
                $this->tenantId,
                $this->shopId,
                $dispatchTarget['conversation_id'],
                $dispatchTarget['message_id'],
            );
        }
    }

    public function failed(Throwable $exception): void
    {
        WebhookEvent::query()
            ->where('id', $this->webhookEventId)
            ->where('tenant_id', $this->tenantId)
            ->where('shop_id', $this->shopId)
            ->update(['status' => 'failed', 'error_code' => 'job_execution_failed']);

        if (! DB::table('tenants')->where('id', $this->tenantId)->exists()) {
            return;
        }

        AuditLog::query()->create([
            'tenant_id' => $this->tenantId,
            'shop_id' => $this->shopId,
            'actor_type' => 'system',
            'event' => 'webhook.job_failed',
            'subject_type' => 'webhook_event',
            'subject_id' => $this->webhookEventId,
            'metadata' => ['correlation_id' => $this->correlationId, 'error_class' => $exception::class],
        ]);
    }

    private function resolveChannelIdentity(): ChannelIdentity
    {
        $attrs = [
            'tenant_id' => $this->tenantId,
            'shop_id' => $this->shopId,
            'channel_id' => $this->channelId,
            'external_user_id' => $this->externalUserId,
        ];

        try {
            return ChannelIdentity::query()->firstOrCreate($attrs, ['link_status' => 'unlinked']);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ChannelIdentity::query()->where($attrs)->firstOrFail();
            }
            throw $e;
        }
    }

    private function resolveConversation(int $channelIdentityId): Conversation
    {
        $existing = Conversation::query()
            ->where('tenant_id', $this->tenantId)
            ->where('shop_id', $this->shopId)
            ->where('channel_id', $this->channelId)
            ->where('channel_identity_id', $channelIdentityId)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return Conversation::query()->create([
            'tenant_id' => $this->tenantId,
            'shop_id' => $this->shopId,
            'channel_id' => $this->channelId,
            'channel_identity_id' => $channelIdentityId,
            'inbox_status' => 'open',
            'handling_mode' => 'ai',
            'conversation_mode' => 'browsing',
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function auditBlocked(int $conversationId, int $messageId, string $event, array $extra): void
    {
        AuditLog::query()->create([
            'tenant_id' => $this->tenantId,
            'shop_id' => $this->shopId,
            'actor_type' => 'system',
            'event' => $event,
            'subject_type' => 'conversation',
            'subject_id' => $conversationId,
            'metadata' => ['message_id' => $messageId, ...$extra],
        ]);
    }
}
