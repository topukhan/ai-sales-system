<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Channels\Jobs\ProcessChannelWebhookJob;
use App\Application\Channels\Jobs\ProcessMerchantSyncWebhookJob;
use App\Application\Conversations\GuardedAutomationDispatcher;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Contracts\InboundAutomationDispatcher;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use RuntimeException;

class WebhookWorkerIsolationTest extends PlatformTestCase
{
    public function test_human_blocked_and_closed_conversations_never_trigger_automated_sending_and_preserve_ordering(): void
    {
        $a = $this->seedTenantFixture('human');
        $dispatched = [];
        $this->app->instance(InboundAutomationDispatcher::class, new class($dispatched) implements InboundAutomationDispatcher
        {
            /** @param array<int, array<string, int>> $log */
            public function __construct(public array &$log) {}

            public function dispatchForInboundMessage(int $tenantId, int $shopId, int $conversationId, int $messageId): void
            {
                $this->log[] = compact('tenantId', 'shopId', 'conversationId', 'messageId');
            }
        });

        $a['conversation']->update([
            'handling_mode' => 'human',
            'last_customer_message_at' => '2026-12-27 10:00:00',
        ]);

        // Out-of-order older message (09:50:00) on HUMAN conversation: persisted, does NOT regress timestamp, 0 automated sends.
        $evHuman = $this->makeChannelEvent($a, 'mid.human.1');
        $jobHuman = new ProcessChannelWebhookJob(
            tenantId: (int) $a['tenant']->id, shopId: (int) $a['shop']->id, channelId: (int) $a['channel']->id,
            webhookEventId: (int) $evHuman->id, externalEventId: 'mid.human.1',
            externalUserId: (string) $a['identity']->external_user_id, body: 'Hello agent?',
            occurredAtIso: '2026-12-27T09:50:00Z', correlationId: 'corr-human-1',
        );
        $this->runThroughMiddleware($jobHuman);

        $this->assertCount(0, $dispatched, 'HUMAN-mode conversation MUST NOT trigger automated sending.');
        $this->assertSame('processed', $evHuman->fresh()->status);
        $this->assertSame('2026-12-27 10:00:00', $a['conversation']->fresh()->last_customer_message_at->format('Y-m-d H:i:s'));
        $msg = Message::query()->where('channel_message_id', 'mid.human.1')->firstOrFail();
        $this->assertTrue((bool) ($msg->metadata['out_of_order'] ?? false));
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.reply_blocked_human')->exists());

        // Re-running same job is idempotent (0 duplicate messages, 0 automation).
        $this->runThroughMiddleware($jobHuman);
        $this->assertSame(1, Message::query()->where('channel_message_id', 'mid.human.1')->count());

        // Default GuardedAutomationDispatcher also rechecks lockForUpdate (in-flight HUMAN takeover race blocked).
        (new GuardedAutomationDispatcher)->dispatchForInboundMessage(
            (int) $a['tenant']->id, (int) $a['shop']->id, (int) $a['conversation']->id, (int) $msg->id,
        );
        $this->assertFalse(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.dispatch_eligible')->exists());

        // Closed conversation in AI mode also blocks automated sending.
        $a['conversation']->update(['handling_mode' => 'ai', 'inbox_status' => 'closed']);
        $evClosed = $this->makeChannelEvent($a, 'mid.closed.1');
        $this->runThroughMiddleware(new ProcessChannelWebhookJob(
            tenantId: (int) $a['tenant']->id, shopId: (int) $a['shop']->id, channelId: (int) $a['channel']->id,
            webhookEventId: (int) $evClosed->id, externalEventId: 'mid.closed.1',
            externalUserId: (string) $a['identity']->external_user_id, body: 'Still there?',
            occurredAtIso: '2026-12-27T10:02:00Z', correlationId: 'corr-closed-1',
        ));
        $this->assertCount(0, $dispatched);
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.reply_blocked_closed')->exists());

        // Re-open in AI mode + newer timestamp -> triggers automation exactly once & advances timestamp.
        $a['conversation']->update(['inbox_status' => 'open']);
        $evAi = $this->makeChannelEvent($a, 'mid.ai.1');
        $this->runThroughMiddleware(new ProcessChannelWebhookJob(
            tenantId: (int) $a['tenant']->id, shopId: (int) $a['shop']->id, channelId: (int) $a['channel']->id,
            webhookEventId: (int) $evAi->id, externalEventId: 'mid.ai.1',
            externalUserId: (string) $a['identity']->external_user_id, body: 'Panjabi price?',
            occurredAtIso: '2026-12-27T10:05:00Z', correlationId: 'corr-ai-1',
        ));

        $this->assertCount(1, $dispatched);
        $this->assertSame('2026-12-27 10:05:00', $a['conversation']->fresh()->last_customer_message_at->format('Y-m-d H:i:s'));
        $this->assertNull(app(ContextStore::class)->tenant());
        $this->assertNull(app(ContextStore::class)->shop());
    }

    public function test_merchant_sync_worker_enforces_stale_ordering_d1_409_cross_tenant_abort_and_sanitized_failed_job(): void
    {
        $a = $this->seedTenantFixture('synca');
        $b = $this->seedTenantFixture('syncb');
        $secret = 'super-secret-whsec-888';

        // Internal shop rejects signed merchant webhook with 409 (D1/OS-06).
        $internalSource = ProductSource::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'name' => 'Internal DB', 'authority_mode' => 'internal', 'encrypted_webhook_secret' => $secret,
        ]);
        $ts = time();
        $intBody = (string) json_encode(['external_event_id' => 'evt-int-1', 'external_product_id' => 'p1', 'name' => 'X', 'price' => 10, 'stock_count' => 1]);
        $this->call('POST', "/webhooks/merchant/{$internalSource->id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $ts,
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', "{$ts}.{$intBody}", $secret),
        ], $intBody)->assertStatus(409);

        // Execute v5 then stale v4 via ProcessMerchantSyncWebhookJob -> v5 applies, v4 ignored_stale.
        $ev5 = $this->makeSourceEvent($a, 'evt-v5');
        $job5 = new ProcessMerchantSyncWebhookJob(
            tenantId: (int) $a['tenant']->id, shopId: (int) $a['shop']->id, productSourceId: (int) $a['source']->id,
            webhookEventId: (int) $ev5->id,
            payload: ['external_product_id' => 'wh-sku-1', 'name' => 'Sync Jacket', 'price' => 1500, 'stock_count' => 6, 'source_version' => 5],
            correlationId: 'corr-v5',
        );
        $this->assertSame(3, $job5->tries);
        $this->assertSame(30, $job5->timeout);
        $this->runThroughMiddleware($job5);
        $this->assertSame('processed', $ev5->fresh()->status);

        $ev4 = $this->makeSourceEvent($a, 'evt-v4');
        $this->runThroughMiddleware(new ProcessMerchantSyncWebhookJob(
            tenantId: (int) $a['tenant']->id, shopId: (int) $a['shop']->id, productSourceId: (int) $a['source']->id,
            webhookEventId: (int) $ev4->id,
            payload: ['external_product_id' => 'wh-sku-1', 'name' => 'Old Jacket', 'price' => 100, 'stock_count' => 99, 'source_version' => 4],
            correlationId: 'corr-v4',
        ));
        $this->assertSame('ignored_stale', $ev4->fresh()->status);
        $prod = Product::query()->where('tenant_id', $a['tenant']->id)->where('external_product_id', 'wh-sku-1')->firstOrFail();
        $this->assertSame('1500.00', $prod->price);
        $this->assertSame(6, AvailabilityRecord::query()->where('product_id', $prod->id)->value('stock_count'));

        // Cross-tenant job context mismatch (Tenant B targeting Tenant A's webhook_event) -> aborted + audited + finally cleared.
        $evCross = $this->makeSourceEvent($a, 'evt-cross');
        $this->runThroughMiddleware(new ProcessMerchantSyncWebhookJob(
            tenantId: (int) $b['tenant']->id, shopId: (int) $b['shop']->id, productSourceId: (int) $a['source']->id,
            webhookEventId: (int) $evCross->id,
            payload: ['external_product_id' => 'wh-sku-1', 'name' => 'Hijack', 'price' => 1, 'stock_count' => 1, 'source_version' => 99],
            correlationId: 'corr-cross',
        ));
        $this->assertSame('received', $evCross->fresh()->status);
        $this->assertSame('1500.00', $prod->fresh()->price);
        $this->assertTrue(AuditLog::query()->where('tenant_id', $b['tenant']->id)->where('event', 'job.tenant_mismatch')->exists());
        $this->assertNull(app(ContextStore::class)->tenant());

        // Failed job handler marks status='failed' with sanitized error_code and zero secrets in audit logs.
        $job5->failed(new RuntimeException("DB failed with {$secret}"));
        $this->assertSame('failed', $ev5->fresh()->status);
        $this->assertSame('job_execution_failed', $ev5->fresh()->error_code);
        $auditDump = (string) json_encode(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'webhook.job_failed')->get()->toArray());
        $this->assertStringNotContainsString($secret, $auditDump);
    }

    /** @param array<string, mixed> $fixture */
    private function makeChannelEvent(array $fixture, string $extId): WebhookEvent
    {
        return WebhookEvent::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'shop_id' => $fixture['shop']->id, 'channel_id' => $fixture['channel']->id,
            'event_source' => 'messenger', 'external_event_id' => $extId,
            'verification_status' => 'verified', 'status' => 'received', 'payload_hash' => hash('sha256', $extId),
            'received_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $fixture */
    private function makeSourceEvent(array $fixture, string $extId): WebhookEvent
    {
        return WebhookEvent::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'shop_id' => $fixture['shop']->id, 'product_source_id' => $fixture['source']->id,
            'event_source' => 'merchant_sync', 'external_event_id' => $extId,
            'verification_status' => 'verified', 'status' => 'received', 'payload_hash' => hash('sha256', $extId),
            'received_at' => now(),
        ]);
    }

    private function runThroughMiddleware(object $job): void
    {
        $middleware = new EnsureJobTenantContext(app(ContextStore::class));
        $middleware->handle($job, fn (object $j) => app()->call([$j, 'handle']));
    }
}
