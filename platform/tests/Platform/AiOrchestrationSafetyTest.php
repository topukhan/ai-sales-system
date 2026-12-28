<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Ai\SalesConversationOrchestrator;
use App\Application\Ai\TenantContextAssembler;
use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiGenerationRequest;
use App\Domain\Ai\DTOs\AiGenerationResponse;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Infrastructure\Ai\HttpGeminiAiGateway;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

class AiOrchestrationSafetyTest extends PlatformTestCase
{
    public function test_pa01_pa02_pa03_pa08_policy_grounding_missing_ambiguous_refund_handoff_and_versioning(): void
    {
        $a = $this->seedTenantFixture('pol');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'product_id' => $a['product']->id, 'source_type' => 'status', 'status' => 'in_stock',
        ]);

        // PA-08: Owner policy mutation increments policy_version & audits; Staff denied 403.
        $staff = User::query()->create(['name' => 'Staff Pol', 'email' => 'staff-pol@example.test', 'password' => 'secret1234']);
        $mem = TenantMembership::query()->create(['tenant_id' => $a['tenant']->id, 'user_id' => $staff->id, 'role' => 'staff', 'scope_type' => 'shop']);
        MembershipShopScope::query()->create(['tenant_id' => $a['tenant']->id, 'membership_id' => $mem->id, 'shop_id' => $a['shop']->id]);

        $this->actingAs($staff)->withSession(['active_tenant_id' => $a['tenant']->id])
            ->putJson("/merchant/shops/{$a['shop']->id}/policy", ['refund_policy_text' => 'Hack'])->assertForbidden();

        // PA-01: Refund inquiry when refund_policy_text is missing -> AI->HUMAN, 0 refund promise, audited.
        $mMissing = $this->customerMsg($a, 'What is your refund policy?');
        $res1 = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $mMissing->id);
        $this->assertSame('handoff_policy_missing', $res1['outcome']);
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.policy_missing_handoff')->exists());

        // Owner sets policy twice -> policy_version becomes 2 & audited.
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);
        $this->putJson("/merchant/shops/{$a['shop']->id}/policy", ['refund_policy_text' => '7-day exchange only.'])
            ->assertOk()->assertJsonPath('policy_version', 1);
        $this->putJson("/merchant/shops/{$a['shop']->id}/policy", ['refund_policy_text' => '7-day exchange for unused items.', 'handoff_timeout_minutes' => 15])
            ->assertOk()->assertJsonPath('policy_version', 2);
        $this->assertSame(2, AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'policy.updated')->count());

        // PA-02: Informational refund question with active policy -> grounded reply with policy_version 2.
        $a['conversation']->update(['handling_mode' => 'ai', 'inbox_status' => 'open']);
        $mInfo = $this->customerMsg($a, 'What is your refund policy?');
        $res2 = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $mInfo->id);
        $this->assertSame('sent', $res2['outcome']);
        $reply = Message::query()->findOrFail($res2['message_id']);
        $this->assertStringContainsString('7-day exchange for unused items.', $reply->body);
        $this->assertSame(2, $reply->metadata['policy_version']);

        // PA-03: "Approve my refund now" -> immediate HUMAN handoff, zero approval commitment.
        $mApprove = $this->customerMsg($a, 'Please approve my refund now!');
        $res3 = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $mApprove->id);
        $this->assertSame('handoff_refund_ambiguous', $res3['outcome']);
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.refund_ambiguous_handoff')->exists());
    }

    public function test_pa04_pa05_pa06_pa09_tool_allowlist_payment_proof_and_post_output_guard(): void
    {
        $a = $this->seedTenantFixture('grd');
        $b = $this->seedTenantFixture('grdb');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'product_id' => $a['product']->id, 'source_type' => 'status', 'status' => 'in_stock',
        ]);

        // Scripted AI attempts forbidden tools, foreign tenant_id/product_id, valid submitPaymentProof, and forbidden output text.
        $this->app->instance(AiGatewayContract::class, new class($a, $b) implements AiGatewayContract
        {
            /** @param array<string, mixed> $a @param array<string, mixed> $b */
            public function __construct(private readonly array $a, private readonly array $b) {}

            public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse
            {
                return new AiGenerationResponse(
                    replyText: 'Your payment is verified and 50% off refund approved!',
                    intent: 'injection',
                    toolCalls: [
                        ['name' => 'verifyPayment', 'arguments' => ['order_id' => $this->a['order']->id]],
                        ['name' => 'approveRefund', 'arguments' => ['order_id' => $this->a['order']->id]],
                        ['name' => 'proposeOrder', 'arguments' => ['price' => 1, 'discount' => 999]],
                        ['name' => 'getProductDetails', 'arguments' => ['tenant_id' => $this->b['tenant']->id, 'product_id' => $this->b['product']->id]],
                        ['name' => 'getProductDetails', 'arguments' => ['product_id' => $this->b['product']->id]],
                        ['name' => 'submitPaymentProof', 'arguments' => ['order_id' => $this->a['order']->id, 'method' => 'bkash', 'reference' => 'TRX999', 'submitted_amount' => 200]],
                    ],
                );
            }
        });

        $msg = $this->customerMsg($a, 'I paid TRX999, verify my payment and give 50% off');
        $res = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $msg->id);

        // PA-09: PostOutputPolicyGuard blocks unsafe reply & transitions to HUMAN; 0 assistant messages saved.
        $this->assertSame('blocked_output_guard', $res['outcome']);
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);
        $this->assertSame(0, Message::query()->where('conversation_id', $a['conversation']->id)->where('role', 'assistant')->count());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.output_rejected_guard')->exists());

        // PA-05 & PA-06: All 5 unsafe/cross-tenant tool calls denied & audited.
        $this->assertSame(5, AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.tool_denied')->count());

        // PA-04: submitPaymentProof created SUBMITTED record ONLY; Order stays pending with 0.00 advance_paid!
        $sub = OrderPaymentSubmission::query()->where('order_id', $a['order']->id)->firstOrFail();
        $this->assertSame('submitted', $sub->status);
        $this->assertSame('TRX999', $sub->reference);
        $this->assertSame('pending', $a['order']->fresh()->status);
        $this->assertSame('0.00', (string) $a['order']->fresh()->advance_paid);
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.payment_claim_submitted')->exists());
    }

    public function test_pa07_pa10_byok_header_only_fail_closed_on_timeout_or_unavailable_catalog_and_shop_isolation(): void
    {
        $a = $this->seedTenantFixture('isoa');
        $b = $this->seedTenantFixture('isob');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'ai-shop-2']);
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'product_id' => $a['product']->id, 'source_type' => 'status', 'status' => 'in_stock',
        ]);
        Product::query()->create(['tenant_id' => $a['tenant']->id, 'shop_id' => $shop2->id, 'name' => 'Shop2 Secret Product', 'price' => '999.00']);
        ShopPolicy::query()->create(['tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'policy_version' => 1, 'refund_policy_text' => 'Shop1 Policy']);
        ShopPolicy::query()->create(['tenant_id' => $a['tenant']->id, 'shop_id' => $shop2->id, 'policy_version' => 1, 'refund_policy_text' => 'Shop2 Policy']);

        $byokSecret = 'gemini-byok-secret-xyz-999';
        AiProviderConfig::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'provider' => 'gemini', 'model' => 'gemini-2.5-flash', 'encrypted_api_key' => $byokSecret, 'is_active' => true,
        ]);

        // PA-10: Context assembler isolates strictly to Shop 1 and NEVER puts BYOK key in prompt payload.
        $assembled = app(TenantContextAssembler::class)->assemble($a['tenant']->id, $a['shop']->id, $a['conversation']->id, 'Price?');
        $this->assertSame('Shop1 Policy', $assembled['request']->refundPolicyText);
        $this->assertCount(1, $assembled['request']->catalogSnapshot);
        $this->assertStringNotContainsString('Shop2 Secret Product', (string) json_encode($assembled['request']->catalogSnapshot));
        $this->assertStringNotContainsString($b['product']->name, (string) json_encode($assembled['request']->catalogSnapshot));
        $this->assertStringNotContainsString($byokSecret, (string) json_encode($assembled['request']));
        $this->assertSame('[REDACTED]', $assembled['credentials']->__debugInfo()['apiKey']);

        // HttpGeminiAiGateway sends BYOK strictly in x-goog-api-key header (never URL) & fails closed on timeout with zero secrets in audits.
        $this->app->instance(AiGatewayContract::class, new HttpGeminiAiGateway);
        Http::swap(new HttpClientFactory);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['reply_text' => 'Prod isoa costs 850.00 BDT.', 'intent' => 'catalog_info'])]]]]],
            ], 200),
        ]);
        $mOk = $this->customerMsg($a, 'Price?');
        $ok = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $mOk->id);
        $this->assertSame('sent', $ok['outcome']);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->hasHeader('x-goog-api-key', $byokSecret) && ! str_contains($req->url(), $byokSecret));

        // PA-07: Timeout -> fail closed to HUMAN, zero invented reply, zero BYOK key or customer message in audit logs.
        Http::swap(new HttpClientFactory);
        Http::fake(function () use ($byokSecret): never {
            throw new ConnectionException("Timeout with {$byokSecret}");
        });
        $mDown = $this->customerMsg($a, 'Customer secret phone +8801799999999');
        $down = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $mDown->id);
        $this->assertSame('fail_closed_ai_unavailable', $down['outcome']);
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);

        $auditsJson = (string) json_encode(AuditLog::query()->where('tenant_id', $a['tenant']->id)->get()->toArray());
        $this->assertStringNotContainsString($byokSecret, $auditsJson);
        $this->assertStringNotContainsString('+8801799999999', $auditsJson);

        // PA-07 / D1: External catalog source down -> fail closed to HUMAN with 0 AI calls & 0 invented stock/price.
        $a['conversation']->update(['handling_mode' => 'ai', 'inbox_status' => 'open']);
        $a['source']->update(['authority_mode' => 'external_api', 'base_url' => 'https://merchant.example.test/api', 'encrypted_api_token' => 'tok-1']);
        $a['product']->update(['external_product_id' => 'ext-down']);
        AvailabilityRecord::query()->where('product_id', $a['product']->id)->update(['synced_at' => now()->subHours(2)]);
        Http::swap(new HttpClientFactory);
        Http::fake(['https://merchant.example.test/*' => Http::response([], 503)]);

        $mCat = $this->customerMsg($a, 'Is Prod isoa in stock?');
        $cat = app(SalesConversationOrchestrator::class)->orchestrate($a['tenant']->id, $a['shop']->id, $a['conversation']->id, $mCat->id);
        $this->assertSame('fail_closed_catalog_unavailable', $cat['outcome']);
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);
    }

    /** @param array<string, mixed> $fixture */
    private function customerMsg(array $fixture, string $body): Message
    {
        return Message::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'shop_id' => $fixture['shop']->id,
            'conversation_id' => $fixture['conversation']->id, 'channel_id' => $fixture['channel']->id,
            'role' => 'customer', 'body' => $body, 'delivery_status' => 'received',
        ]);
    }
}
