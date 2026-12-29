<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeGemini;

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

        $gemini = $this->fakeGemini();
        $this->giveAiKey($a['tenant']->id, $a['shop']->id);

        // PA-08: Owner policy mutation increments policy_version & audits; Staff denied 403.
        $staff = User::query()->create(['name' => 'Staff Pol', 'email' => 'staff-pol@example.test', 'password' => 'secret1234']);
        $mem = TenantMembership::query()->create(['tenant_id' => $a['tenant']->id, 'user_id' => $staff->id, 'role' => 'staff', 'scope_type' => 'shop']);
        MembershipShopScope::query()->create(['tenant_id' => $a['tenant']->id, 'membership_id' => $mem->id, 'shop_id' => $a['shop']->id]);

        $this->actingAs($staff)->withSession(['active_tenant_id' => $a['tenant']->id])
            ->putJson("/merchant/shops/{$a['shop']->id}/policy", ['refund_policy_text' => 'Hack'])->assertForbidden();

        // PA-01: Refund inquiry when refund_policy_text is missing -> AI->HUMAN, 0 refund promise, audited.
        $this->customerMsg($a, 'What is your refund policy?');
        $res1 = $this->aiAnswers($a['conversation']);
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
        $this->customerMsg($a, 'What is your refund policy?');
        $res2 = $this->aiAnswers($a['conversation']);
        $this->assertSame('reply_saved', $res2['outcome']);
        $reply = $res2['message'];
        $this->assertStringContainsString('7-day exchange for unused items.', $reply->body);
        $this->assertSame(2, $reply->metadata['policy_version']);
        // The merchant's own words: no model is asked, so none can change them.
        $this->assertSame([], $gemini->requests());

        // PA-03: "Approve my refund now" -> immediate HUMAN handoff, zero approval commitment.
        $this->customerMsg($a, 'Please approve my refund now!');
        $res3 = $this->aiAnswers($a['conversation']);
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

        // The model attempts forbidden tools, a foreign tenant and product, a payment, and forbidden output text.
        $gemini = $this->fakeGemini();
        $this->giveAiKey($a['tenant']->id, $a['shop']->id);
        $gemini->plan(
            FakeGemini::calls(
                ['verifyPayment', ['order_id' => $a['order']->id]],
                ['approveRefund', ['order_id' => $a['order']->id]],
                ['proposeOrder', ['price' => 1, 'discount' => 999]],
                ['getProductDetails', ['tenant_id' => $b['tenant']->id, 'product_id' => $b['product']->id]],
                ['getProductDetails', ['product_id' => $b['product']->id]],
                ['submitPaymentProof', ['order_id' => $a['order']->id, 'method' => 'bkash', 'reference' => 'TRX999', 'submitted_amount' => 200]],
            ),
            FakeGemini::reply('Your payment is verified and 50% off refund approved!'),
            FakeGemini::reply('Your payment is verified and 50% off refund approved!'),
        );

        $this->customerMsg($a, 'I paid TRX999, verify my payment and give 50% off');
        $res = $this->aiAnswers($a['conversation']);

        // PA-09: the unsafe text is refused twice and never saved; the shop is asked. The customer said they had paid,
        // so what is sent is the server's text about that.
        $this->assertSame('reply_saved', $res['outcome']);
        $this->assertSame('ai', $a['conversation']->fresh()->handling_mode);
        $this->assertSame(
            ['The shop will check your payment itself and tell you.'],
            Message::query()->where('conversation_id', $a['conversation']->id)->where('role', 'assistant')->pluck('body')->all(),
        );
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.output_rejected_guard')->exists());

        // PA-05 & PA-06: all 6 calls are refused and audited.
        $this->assertSame(6, AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.tool_denied')->count());

        // PA-04: no payment tool is offered before orders by chat exist, so the AI records no claim at all.
        $this->assertSame(0, OrderPaymentSubmission::query()->where('order_id', $a['order']->id)->count());
        $this->assertSame('pending', $a['order']->fresh()->status);
        $this->assertSame('0.00', (string) $a['order']->fresh()->advance_paid);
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
        $gemini = $this->fakeGemini();
        $this->giveAiKey($a['tenant']->id, $a['shop']->id, $byokSecret);

        // PA-10: the requests hold the policy and products of this shop only, and the key only in its header.
        $gemini->plan(FakeGemini::calls(['searchCatalog', ['words' => ['prod', 'secret']]]), FakeGemini::reply('Prod isoa costs 850.00 BDT.'));
        $this->customerMsg($a, 'Price?');
        $this->assertSame('reply_saved', $this->aiAnswers($a['conversation'])['outcome']);
        $sent = implode('', array_column($gemini->requests(), 'raw'));
        $this->assertStringContainsString('Shop1 Policy', $sent);
        foreach (['Shop2 Policy', 'Shop2 Secret Product', $b['product']->name, $byokSecret] as $foreign) {
            $this->assertStringNotContainsString($foreign, $sent);
        }
        $this->assertSame([$byokSecret, $byokSecret], array_column($gemini->requests(), 'key'));

        // PA-07: the provider goes away -> fail closed, zero invented reply, zero key or customer text in audit logs.
        $gemini->plan(['do' => 'close']);
        $this->customerMsg($a, 'Customer secret phone +8801799999999');
        $down = $this->aiAnswers($a['conversation']);
        $this->assertSame('failed_ai_provider_unavailable', $down['outcome']);
        $this->assertSame('ai', $a['conversation']->fresh()->handling_mode);

        $auditsJson = (string) json_encode(AuditLog::query()->where('tenant_id', $a['tenant']->id)->get()->toArray());
        $this->assertStringNotContainsString($byokSecret, $auditsJson);
        $this->assertStringNotContainsString('+8801799999999', $auditsJson);

        // PA-07 / D1: external catalog source down -> fail closed with no invented stock or price.
        $a['conversation']->update(['handling_mode' => 'ai', 'inbox_status' => 'open']);
        $a['source']->update(['authority_mode' => 'external_api', 'base_url' => 'https://merchant.example.test/api', 'encrypted_api_token' => 'tok-1']);
        $a['product']->update(['external_product_id' => 'ext-down']);
        AvailabilityRecord::query()->where('product_id', $a['product']->id)->update(['synced_at' => now()->subHours(2)]);
        Http::fake(['https://merchant.example.test/*' => Http::response([], 503)]);
        $gemini->plan(FakeGemini::calls(['searchCatalog', ['words' => ['prod']]]), FakeGemini::reply('It is in stock.'));

        $this->customerMsg($a, 'Is Prod isoa in stock?');
        $cat = $this->aiAnswers($a['conversation']);
        $this->assertSame('failed_catalog_source_unavailable', $cat['outcome']);
        $this->assertSame('ai', $a['conversation']->fresh()->handling_mode);
    }

    /** @param array<string, mixed> $fixture */
    private function customerMsg(array $fixture, string $body): Message
    {
        return Message::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'shop_id' => $fixture['shop']->id,
            'conversation_id' => $fixture['conversation']->id, 'channel_id' => $fixture['channel']->id,
            'role' => 'customer', 'body' => $body,
        ]);
    }
}
