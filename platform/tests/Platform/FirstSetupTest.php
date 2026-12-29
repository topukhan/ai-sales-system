<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Support\Str;

/** A new merchant's whole way, from registering to a finished setup, only through the addresses a browser uses. */
class FirstSetupTest extends PlatformTestCase
{
    public function test_a_new_merchant_finishes_the_setup_without_any_other_help(): void
    {
        $this->withoutVite();
        $this->fakeMeta()->knowsPage('100200300', 'fake-page-token-000001');

        $this->postJson('/register', [
            'name' => 'Rupa', 'email' => 'rupa@example.test', 'password' => 'secret1234', 'password_confirmation' => 'secret1234',
        ])->assertRedirect('/');
        $this->get('/')->assertOk()->assertViewHas('props.businesses', []);

        $shopId = $this->postJson('/merchant/tenants', ['name' => 'Rupa Fashion', 'shop_name' => 'Rupa Dhaka', 'submission_key' => (string) Str::uuid()])
            ->assertCreated()->json('shop_id');
        $this->get('/')->assertOk()->assertViewHas('props.shops', [['id' => $shopId, 'name' => 'Rupa Dhaka']]);

        $shop = "/merchant/shops/{$shopId}";
        $missing = fn (): array => array_column(array_filter($this->getJson("{$shop}/setup")->assertOk()->json('status'), fn (array $row): bool => $row['is_missing']), 'key');
        $this->assertCount(9, $missing());

        $this->patchJson($shop, ['name' => 'Rupa Dhaka', 'timezone' => 'Asia/Dhaka'])->assertOk();
        $messenger = $this->postJson("{$shop}/channels", ['type' => 'messenger', 'name' => 'Rupa page', 'external_identifier' => '100200300', 'access_token' => 'fake-page-token-000001'])
            ->assertCreated()->json('id');
        $this->postJson("{$shop}/channels", ['type' => 'whatsapp', 'name' => 'Rupa WhatsApp', 'external_identifier' => '5551234567', 'access_token' => 'fake-phone-token-00001'])->assertCreated();
        $this->assertSame(['delivery_areas', 'cod_fee', 'free_delivery', 'advance_rule', 'refund_policy', 'handoff_timeout', 'ai_key'], $missing());

        $this->postJson("{$shop}/delivery-zones", ['name' => 'Inside Dhaka', 'charge' => '60'])->assertCreated();
        $this->putJson("{$shop}/policy", ['refund_policy_text' => 'Exchange within 7 days.', 'handoff_timeout_minutes' => 15])->assertOk();
        $this->putJson("{$shop}/policy", ['cod_enabled' => true, 'cod_fee' => '20'])->assertOk();
        $this->putJson("{$shop}/policy", ['free_delivery_enabled' => true, 'free_delivery_threshold' => '2000'])->assertOk();
        $this->putJson("{$shop}/policy", ['advance_rule' => 'ask', 'advance_amount' => '200'])->assertOk();
        $this->assertSame(['ai_key'], $missing());
        $this->putJson("{$shop}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000001'])->assertOk();

        $this->assertSame([], $missing());
        $this->getJson("{$shop}/setup")->assertJsonPath('channels.0.id', $messenger)->assertJsonPath('policy.cod_fee', '20.00')
            ->assertJsonPath('delivery_zones.0.charge', '60.00')->assertJsonPath('policy.advance_rule', 'ask');
        $this->get("{$shop}/inbox")->assertOk();
    }
}
