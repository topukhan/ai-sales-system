<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Conversations\InboxActionService;
use App\Application\Orders\OrderAcceptance;
use App\Application\Orders\OrderCancellationService;
use App\Application\Orders\OrderDrafts;
use App\Application\Orders\OrderQuotes;
use App\Application\Orders\PaymentService;
use App\Application\Setup\ShopActor;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Context\ContextStore;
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
use Tests\Support\FakeGemini;
use Tests\Support\SendsWebhooks;

class ReleaseGateArchitectureAndParityTest extends PlatformTestCase
{
    use SendsWebhooks;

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
            'cod_enabled' => true, 'cod_fee' => '20.00',
        ]);
        $zone = DeliveryZone::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'name' => 'Dhaka', 'charge' => '60.00',
        ]);

        $webCh = Channel::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'type' => 'website', 'name' => 'Web', 'external_identifier' => 'web-par-1', 'status' => 'active', 'connection' => 'confirmed',
        ]);
        $waCh = Channel::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'type' => 'whatsapp', 'name' => 'WA', 'external_identifier' => 'wa-par-1', 'status' => 'active', 'connection' => 'confirmed',
        ]);

        $gemini = $this->fakeGemini();
        $this->giveAiKey($a['tenant']->id, $a['shop']->id);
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

            $gemini->plan(FakeGemini::reply("{$a['product']->name} is available."), FakeGemini::calls(['requestHumanHandoff', ['reason' => 'asked_for_person']]));

            // 1. Browse via the shared turn of the AI
            Message::query()->create([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
                'conversation_id' => $conv->id, 'channel_id' => $channel->id,
                'role' => 'customer', 'body' => "Tell me about {$a['product']->name}",
            ]);
            $browseRes = $this->aiAnswers($conv);
            $this->assertSame('reply_saved', $browseRes['outcome']);
            $replyText = $browseRes['message']->body;

            // 2. Order via the shared services of the order form
            $conv->update(['handling_mode' => 'human']);
            $order = $this->orderByServices($a, $conv, ['phone' => '01755000001', 'delivery_zone_id' => $zone->id, 'payment_method' => 'cod']);
            $conv->update(['handling_mode' => 'ai']);

            // 3. Unknown query -> shared HUMAN handoff + HandoffEpisode
            Message::query()->create([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
                'conversation_id' => $conv->id, 'channel_id' => $channel->id,
                'role' => 'customer', 'body' => 'Do you ship to Mars?',
            ]);
            $handoffRes = $this->aiAnswers($conv);
            $this->assertStringStartsWith('handoff_', $handoffRes['outcome']);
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
        config()->set(['messaging.auto_reply' => 'ai', 'messaging.quiet_seconds' => 0]);
        $a = $this->seedTenantFixture('e2e');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
            'source_type' => 'status', 'status' => 'in_stock',
        ]);
        $page = $a['channel']->external_identifier;
        $this->fakeGemini();
        $this->giveAiKey($a['tenant']->id, $a['shop']->id);

        // 1. Signed Messenger webhook -> saved (200), processed and answered by the queue
        $this->webhook('messenger', self::page($page, self::says('e2e-psid-1', 'mid.e2e.1', "Price of {$a['product']->name}?")))->assertOk();
        $this->assertNull(app(ContextStore::class)->tenant());

        $conv = Conversation::query()->where('tenant_id', $a['tenant']->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(1, Message::query()->where('conversation_id', $conv->id)->where('role', 'assistant')->count());

        // 2. Merchant takes over via InboxActionService (AI -> HUMAN); next webhook MUST NOT generate AI reply.
        app(InboxActionService::class)->updateStatus($a['tenant']->id, $a['shop']->id, $conv->id, 'human', $a['user']->id);
        $this->webhook('messenger', self::page($page, self::says('e2e-psid-1', 'mid.e2e.2', 'Any discount?')))->assertOk();
        $this->assertSame(1, Message::query()->where('conversation_id', $conv->id)->where('role', 'assistant')->count());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.reply_blocked_human')->exists());

        // 3. Order -> Payment proof -> Owner verify -> Cancel-only lifecycle
        $order = $this->orderByServices($a, $conv->fresh(), ['phone' => '01766000001', 'payment_method' => 'prepaid']);
        $sub = app(PaymentService::class)->submitPaymentProof($a['tenant']->id, $a['shop']->id, $order->id, [
            'method' => 'bkash', 'reference' => 'E2E-TRX', 'submitted_amount' => 200,
        ]);
        $verified = app(PaymentService::class)->verifySubmission($a['tenant']->id, $a['shop']->id, $order->id, $sub->id, 'verified', $a['user']->id, '200.00');
        $this->assertSame('200.00', (string) $verified->advance_paid);
        $cancelled = app(OrderCancellationService::class)->cancel(new ShopActor($a['tenant']->id, $a['user']->id, $a['shop']->id), $order->id, 1, 'E2E cancel');
        $this->assertSame('cancelled', $cancelled->status);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $fields
     */
    private function orderByServices(array $a, Conversation $chat, array $fields): Order
    {
        $actor = new ShopActor((int) $a['tenant']->id, (int) $a['user']->id, (int) $a['shop']->id);
        app(OrderDrafts::class)->save($actor, (int) $chat->id, $fields + [
            'items' => [['product_id' => $a['product']->id, 'quantity' => 1]], 'customer_name' => 'Buyer', 'delivery_address' => 'Dhaka',
        ]);
        $quote = app(OrderQuotes::class)->forMember($actor, (int) $chat->id, false)['quote'];

        return app(OrderAcceptance::class)->byMember($actor, (int) $chat->id, (int) $quote->id, 'by phone')->order;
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
