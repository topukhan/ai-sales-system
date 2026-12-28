<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Ai\SalesConversationOrchestrator;
use App\Application\Channels\Jobs\ProcessChannelWebhookJob;
use App\Application\Conversations\InboxActionService;
use App\Application\Orders\OrderCancellationService;
use App\Application\Orders\OrderService;
use App\Application\Orders\PaymentService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Http\Middleware\Tenancy\ResolveShopContext;
use App\Http\Middleware\Tenancy\ResolveTenantContext;
use App\Http\Middleware\Webhooks\VerifyMerchantWebhookSignature;
use App\Http\Middleware\Webhooks\VerifyMetaWebhookSignature;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ReleaseGateArchitectureAndParityTest extends PlatformTestCase
{
    public function test_every_merchant_and_webhook_route_enforces_security_middleware_and_domain_layer_has_zero_infra_or_http_imports(): void
    {
        $checked = 0;

        /** @var RoutingRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'merchant/') && ! str_starts_with($uri, 'webhooks/')) {
                continue;
            }
            $checked++;
            $middleware = $route->gatherMiddleware();
            $methods = $route->methods();

            if (str_starts_with($uri, 'webhooks/')) {
                if (in_array('POST', $methods, true)) {
                    $hasHmac = collect($middleware)->contains(
                        fn (mixed $m): bool => is_string($m)
                            && (str_starts_with($m, VerifyMetaWebhookSignature::class) || $m === VerifyMerchantWebhookSignature::class)
                    );
                    $this->assertTrue($hasHmac, "Webhook POST route [{$uri}] MUST enforce pre-parse HMAC middleware.");
                }

                continue;
            }

            $this->assertContains('auth', $middleware, "Merchant route [{$uri}] MUST require auth middleware.");

            // Choosing a business and creating one happen before any business is active.
            if (in_array($uri, ['merchant/tenant/switch', 'merchant/tenants'], true)) {
                continue;
            }

            $this->assertContains(ResolveTenantContext::class, $middleware, "Merchant route [{$uri}] MUST enforce ResolveTenantContext.");

            if (str_starts_with($uri, 'merchant/shops/{shop}')) {
                $this->assertContains(ResolveShopContext::class, $middleware, "Shop route [{$uri}] MUST enforce ResolveShopContext.");
            }
        }

        $this->assertGreaterThanOrEqual(30, $checked, 'Expected all merchant and webhook routes to be audited.');

        // Domain boundary purity: Domain classes NEVER import Http, Infrastructure, Http facade, or vendor AI SDK.
        $domainDir = app_path('Domain');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($domainDir));
        $scannedFiles = 0;
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $scannedFiles++;
            $content = (string) file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('use App\\Http\\', $content, "Domain file {$file->getFilename()} imports App\\Http.");
            $this->assertStringNotContainsString('use App\\Infrastructure\\', $content, "Domain file {$file->getFilename()} imports App\\Infrastructure.");
            $this->assertStringNotContainsString('use Illuminate\\Support\\Facades\\Http', $content, "Domain file {$file->getFilename()} imports Http facade.");
            $this->assertStringNotContainsString('use Laravel\\Ai\\', $content, "Domain file {$file->getFilename()} imports Laravel\\Ai.");
        }

        $this->assertGreaterThanOrEqual(40, $scannedFiles);
    }

    public function test_ci01_three_channel_shared_core_parity_website_messenger_and_whatsapp(): void
    {
        $a = $this->seedTenantFixture('par');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
            'source_type' => 'status', 'status' => 'in_stock',
        ]);
        ShopPolicy::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'policy_version' => 1,
            'cod_enabled' => true, 'cod_fee' => '20.00', 'advance_payment_mode' => 'none',
        ]);
        $zone = DeliveryZone::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'name' => 'Dhaka', 'charge' => '60.00',
        ]);

        $webCh = Channel::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'type' => 'website', 'name' => 'Web', 'external_identifier' => 'web-par-1',
        ]);
        $waCh = Channel::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'type' => 'whatsapp', 'name' => 'WA', 'external_identifier' => 'wa-par-1',
        ]);

        $channels = ['website' => $webCh, 'messenger' => $a['channel'], 'whatsapp' => $waCh];
        $snapshots = [];

        foreach ($channels as $type => $channel) {
            $identity = ChannelIdentity::query()->create([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
                'channel_id' => $channel->id, 'external_user_id' => "ext-{$type}-1", 'link_status' => 'unlinked',
            ]);
            $conv = Conversation::query()->create([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
                'channel_id' => $channel->id, 'channel_identity_id' => $identity->id,
                'handling_mode' => 'ai', 'inbox_status' => 'open', 'conversation_mode' => 'browsing',
            ]);

            // 1. Browse via shared SalesConversationOrchestrator
            $mBrowse = Message::query()->create([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
                'conversation_id' => $conv->id, 'channel_id' => $channel->id,
                'role' => 'customer', 'body' => "Tell me about {$a['product']->name}", 'delivery_status' => 'received',
            ]);
            $browseRes = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $conv->id, $mBrowse->id);
            $this->assertSame('sent', $browseRes['outcome']);
            $replyText = Message::query()->findOrFail($browseRes['message_id'])->body;

            // 2. Order via shared OrderService
            $order = app(OrderService::class)->createOrder($a['tenant']->id, $a['shop']->id, $conv->id, [
                'idempotency_key' => "idem-{$type}", 'customer_name' => 'Buyer', 'phone' => '01755000001',
                'delivery_address' => 'Dhaka', 'delivery_zone_id' => $zone->id, 'payment_method' => 'cod',
                'items' => [['product_id' => $a['product']->id, 'quantity' => 1]],
            ]);

            // 3. Unknown query -> shared HUMAN handoff + HandoffEpisode
            $mUnknown = Message::query()->create([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
                'conversation_id' => $conv->id, 'channel_id' => $channel->id,
                'role' => 'customer', 'body' => 'Do you ship to Mars?', 'delivery_status' => 'received',
            ]);
            $handoffRes = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $conv->id, $mUnknown->id);
            $this->assertSame('handoff_triggered', $handoffRes['outcome']);
            $this->assertSame('human', $conv->fresh()->handling_mode);
            $this->assertTrue(HandoffEpisode::query()->where('conversation_id', $conv->id)->exists());

            $snapshots[$type] = [
                'reply' => $replyText,
                'status' => $order->status,
                'subtotal' => (string) $order->subtotal,
                'delivery_charge' => (string) $order->delivery_charge,
                'cod_fee' => (string) $order->cod_fee,
                'grand_total' => (string) $order->grand_total,
            ];
        }

        // CI-01: Identical core behavior & bcmath totals across Website, Messenger, and WhatsApp.
        $this->assertSame($snapshots['website'], $snapshots['messenger']);
        $this->assertSame($snapshots['website'], $snapshots['whatsapp']);
        $this->assertSame('930.00', $snapshots['website']['grand_total']);
    }

    public function test_end_to_end_signed_webhook_to_ai_to_human_takeover_to_order_payment_cancel(): void
    {
        Queue::fake();
        $a = $this->seedTenantFixture('e2e');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
            'source_type' => 'status', 'status' => 'in_stock',
        ]);
        $secret = 'e2e-meta-secret';
        config()->set('webhooks.meta_app_secret', $secret);

        // 1. Signed Messenger webhook -> queued async (202)
        $body1 = (string) json_encode([
            'entry' => [[
                'id' => $a['channel']->external_identifier,
                'messaging' => [[
                    'sender' => ['id' => 'e2e-psid-1'],
                    'message' => ['mid' => 'mid.e2e.1', 'text' => "Price of {$a['product']->name}?"],
                ]],
            ]],
        ]);
        $this->call('POST', '/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body1, $secret),
        ], $body1)->assertStatus(202);

        $ev1 = WebhookEvent::query()->where('external_event_id', 'mid.e2e.1')->firstOrFail();
        $job1 = new ProcessChannelWebhookJob(
            $a['tenant']->id, $a['shop']->id, $a['channel']->id, $ev1->id,
            'mid.e2e.1', 'e2e-psid-1', "Price of {$a['product']->name}?", null, 'corr-e2e-1',
        );
        (new EnsureJobTenantContext(app(ContextStore::class)))->handle($job1, fn (object $j) => app()->call([$j, 'handle']));
        $this->assertNull(app(ContextStore::class)->tenant());

        $conv = Conversation::query()->where('tenant_id', $a['tenant']->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(1, Message::query()->where('conversation_id', $conv->id)->where('role', 'assistant')->count());

        // 2. Merchant takes over via InboxActionService (AI -> HUMAN); next webhook MUST NOT generate AI reply.
        app(InboxActionService::class)->updateStatus($a['tenant']->id, $a['shop']->id, $conv->id, 'human', $a['user']->id);
        $ev2 = WebhookEvent::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $a['channel']->id,
            'event_source' => 'messenger', 'external_event_id' => 'mid.e2e.2',
            'verification_status' => 'verified', 'status' => 'received', 'payload_hash' => hash('sha256', '2'), 'received_at' => now(),
        ]);
        $job2 = new ProcessChannelWebhookJob(
            $a['tenant']->id, $a['shop']->id, $a['channel']->id, $ev2->id,
            'mid.e2e.2', 'e2e-psid-1', 'Any discount?', null, 'corr-e2e-2',
        );
        (new EnsureJobTenantContext(app(ContextStore::class)))->handle($job2, fn (object $j) => app()->call([$j, 'handle']));
        $this->assertSame(1, Message::query()->where('conversation_id', $conv->id)->where('role', 'assistant')->count());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.reply_blocked_human')->exists());

        // 3. Order -> Payment proof -> Owner verify -> Cancel-only lifecycle
        $order = app(OrderService::class)->createOrder($a['tenant']->id, $a['shop']->id, $conv->id, [
            'idempotency_key' => 'e2e-ord-1', 'customer_name' => 'E2E', 'phone' => '01766000001',
            'delivery_address' => 'Dhaka', 'payment_method' => 'partial_advance',
            'items' => [['product_id' => $a['product']->id, 'quantity' => 1]],
        ]);
        $sub = app(PaymentService::class)->submitPaymentProof($a['tenant']->id, $a['shop']->id, $order->id, [
            'method' => 'bkash', 'reference' => 'E2E-TRX', 'submitted_amount' => 200,
        ]);
        $verified = app(PaymentService::class)->verifySubmission($a['tenant']->id, $a['shop']->id, $order->id, $sub->id, 'verified', $a['user']->id);
        $this->assertSame('200.00', (string) $verified->advance_paid);
        $cancelled = app(OrderCancellationService::class)->cancel($a['tenant']->id, $a['shop']->id, $order->id, 'E2E cancel', 'merchant', $a['user']->id);
        $this->assertSame('cancelled', $cancelled->status);
    }

    public function test_production_redis_queue_webhook_and_env_example_config_safety(): void
    {
        // Queue retry_after MUST exceed the job timeout (30s) to prevent duplicate mid-flight execution.
        $this->assertGreaterThan(30, (int) config('queue.connections.database.retry_after'));
        $this->assertGreaterThan(30, (int) config('queue.connections.redis.retry_after'));

        // Redis queue/lock DB (0) MUST stay isolated from cache/rate-limit DB (1).
        $this->assertNotSame(
            (string) config('database.redis.default.database'),
            (string) config('database.redis.cache.database'),
        );
        $this->assertSame('cache', (string) config('cache.stores.redis.connection'));

        // Webhook replay window bounded & sane.
        $window = (int) config('webhooks.replay_window_seconds');
        $this->assertGreaterThanOrEqual(30, $window);
        $this->assertLessThanOrEqual(600, $window);

        // .env.example documents production keys with strictly blank secret values.
        $envExample = (string) file_get_contents(base_path('.env.example'));
        foreach (['META_APP_SECRET=', 'WHATSAPP_APP_SECRET=', 'WEBHOOK_REPLAY_WINDOW_SECONDS=300', 'REDIS_CACHE_DB=1', 'SESSION_SECURE_COOKIE=', 'LOG_DAILY_DAYS=14'] as $needle) {
            $this->assertStringContainsString($needle, $envExample);
        }
        foreach (['META_APP_SECRET', 'WHATSAPP_APP_SECRET', 'MESSENGER_APP_SECRET', 'GEMINI_API_KEY'] as $secretKey) {
            $this->assertMatchesRegularExpression("/^{$secretKey}=$/m", $envExample, "{$secretKey} must stay blank in .env.example.");
        }
    }
}
