<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_v2_addresses_and_tables_do_not_exist_in_v1_mode(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/merchant/audit-logs')->assertNotFound();
        $this->actingAs($user)->postJson('/merchant/tenant/switch', ['tenant_id' => 1])->assertNotFound();
        $this->getJson('/merchant/shops/1/inbox/conversations')->assertNotFound();
        $this->postJson('/webhooks/messenger')->assertNotFound();
        $this->postJson('/webhooks/merchant/1')->assertNotFound();

        $this->assertTrue(Schema::hasTable('merchants'));
        $this->assertFalse(Schema::hasTable('tenants'));
    }

    public function test_v1_registration_still_creates_the_merchant(): void
    {
        $this->get('/register')->assertOk()->assertDontSee('accountOnly', false);
        $this->post('/register', [
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret1234', 'password_confirmation' => 'secret1234', 'merchant_name' => 'Old Shop',
        ])->assertRedirect('/')->assertSessionHas('current_merchant_id', Merchant::query()->sole()->id);

        $this->assertSame('Old Shop', User::query()->sole()->merchants()->sole()->name);
    }
}
