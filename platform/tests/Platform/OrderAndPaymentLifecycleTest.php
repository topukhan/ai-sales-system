<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Conversations\Models\ConversationSlot;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Support\Facades\Http;

class OrderAndPaymentLifecycleTest extends PlatformTestCase
{
    public function test_os01_os02_authoritative_bcmath_snapshot_idempotency_stock_fail_closed_and_duplicate_phone_warning(): void
    {
        $a = $this->seedTenantFixture('ord1');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
            'source_type' => 'count', 'status' => 'low_stock', 'stock_count' => 3,
        ]);
        ShopPolicy::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'policy_version' => 1,
            'cod_enabled' => true, 'cod_fee' => '20.00', 'free_delivery_enabled' => true, 'free_delivery_threshold' => '2000.00',
        ]);
        $zone = DeliveryZone::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'name' => 'Inside Dhaka', 'charge' => '60.00',
        ]);

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);
        $url = "/merchant/shops/{$a['shop']->id}/orders";

        // OS-01 & OS-02: forged price/discount/totals ignored; phone matches existing tenant customer -> duplicate_phone_warning=true (non-blocking).
        $payload = [
            'conversation_id' => $a['conversation']->id,
            'idempotency_key' => 'ord-key-001',
            'customer_name' => 'Topu Buyer',
            'phone' => '01711-000001',
            'delivery_address' => 'Dhanmondi, Dhaka',
            'delivery_zone_id' => $zone->id,
            'payment_method' => 'cod',
            'price' => 1,
            'discount' => 500,
            'grand_total' => 1,
            'advance_paid' => 999,
            'payment_status' => 'verified',
            'items' => [['product_id' => $a['product']->id, 'quantity' => 2]],
        ];

        $r1 = $this->postJson($url, $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('payment_status', 'not_required')
            ->assertJsonPath('normalized_phone', '+8801711000001')
            ->assertJsonPath('subtotal', '1700.00')
            ->assertJsonPath('discount', '0.00')
            ->assertJsonPath('delivery_charge', '60.00')
            ->assertJsonPath('cod_fee', '20.00')
            ->assertJsonPath('grand_total', '1780.00')
            ->assertJsonPath('advance_paid', '0.00')
            ->assertJsonPath('due_amount', '1780.00')
            ->assertJsonPath('cod_collectible', '1780.00')
            ->assertJsonPath('duplicate_phone_warning', true);

        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'order.duplicate_phone_warning')->exists());

        // Idempotent retry with same key collapses to exact same order ID (zero duplicates).
        $r2 = $this->postJson($url, $payload)->assertCreated();
        $this->assertSame($r1->json('id'), $r2->json('id'));
        $this->assertSame(1, Order::query()->where('idempotency_key', 'ord-key-001')->count());

        // Free-delivery threshold boundary (3 * 850 = 2550 >= 2000 -> delivery_charge 0.00).
        $this->postJson($url, array_merge($payload, [
            'idempotency_key' => 'ord-key-free',
            'phone' => '01812000099',
            'items' => [['product_id' => $a['product']->id, 'quantity' => 3]],
        ]))->assertCreated()
            ->assertJsonPath('subtotal', '2550.00')
            ->assertJsonPath('delivery_charge', '0.00')
            ->assertJsonPath('grand_total', '2570.00')
            ->assertJsonPath('duplicate_phone_warning', false);

        // Quantity exceeding stock_count rejected 422.
        $this->postJson($url, array_merge($payload, [
            'idempotency_key' => 'ord-key-over',
            'items' => [['product_id' => $a['product']->id, 'quantity' => 4]],
        ]))->assertUnprocessable();

        // External merchant API unavailable -> fails closed 503 (zero fabricated order).
        $a['source']->update(['authority_mode' => 'external_api', 'base_url' => 'https://ext-ord.example.test/api', 'encrypted_api_token' => 'tok']);
        $a['product']->update(['external_product_id' => 'ext-1']);
        AvailabilityRecord::query()->where('product_id', $a['product']->id)->update(['synced_at' => now()->subHours(2)]);
        Http::swap(new HttpClientFactory);
        Http::fake(['https://ext-ord.example.test/*' => Http::response([], 503)]);

        $this->postJson($url, array_merge($payload, ['idempotency_key' => 'ord-key-503']))->assertStatus(503);
        $this->assertFalse(Order::query()->where('idempotency_key', 'ord-key-503')->exists());
    }

    public function test_os03_os04_p04_payment_proof_vs_owner_admin_verify_reject_and_staff_403(): void
    {
        $a = $this->seedTenantFixture('pay');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
            'source_type' => 'status', 'status' => 'in_stock',
        ]);
        ShopPolicy::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'policy_version' => 1,
            'cod_enabled' => true, 'cod_fee' => '20.00', 'advance_rule' => 'required', 'advance_amount' => '300.00',
        ]);
        $zone = DeliveryZone::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'name' => 'Dhaka', 'charge' => '60.00',
        ]);

        $staff = $this->makeScopedMember($a['tenant']->id, $a['shop']->id, 'staff', 'staff-pay@example.test');
        $admin = $this->makeScopedMember($a['tenant']->id, $a['shop']->id, 'admin', 'admin-pay@example.test');

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);
        $orderRes = $this->postJson("/merchant/shops/{$a['shop']->id}/orders", [
            'conversation_id' => $a['conversation']->id, 'idempotency_key' => 'pay-ord-1',
            'customer_name' => 'Buyer', 'phone' => '01911000011', 'delivery_address' => 'Dhaka',
            'delivery_zone_id' => $zone->id, 'payment_method' => 'cod',
            'items' => [['product_id' => $a['product']->id, 'quantity' => 2]],
        ])->assertCreated()->assertJsonPath('payment_status', 'awaiting_payment')->assertJsonPath('grand_total', '1780.00');
        $oid = (int) $orderRes->json('id');

        // Confirm blocked while awaiting_payment (422).
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/confirm")->assertUnprocessable();

        // OS-03: Payment proof submitted -> proof_submitted ONLY, Order stays pending, advance_paid stays 0.00.
        $sub1 = $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/payments", [
            'method' => 'bkash', 'reference' => 'TRX-BAD', 'submitted_amount' => 300,
        ])->assertCreated()->assertJsonPath('status', 'submitted');
        $sub1Id = (int) $sub1->json('id');

        $this->getJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}")
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('payment_status', 'proof_submitted')
            ->assertJsonPath('advance_paid', '0.00');

        // Confirm STILL blocked while proof_submitted (P04).
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/confirm")->assertUnprocessable();

        // OS-04: Staff denied 403 on verify.
        $this->actingAs($staff)->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/payments/{$sub1Id}/verify", ['decision' => 'verified'])
            ->assertForbidden();

        // Admin rejects bad proof -> order returns to awaiting_payment, advance_paid remains 0.00.
        $this->actingAs($admin)->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/payments/{$sub1Id}/verify", [
                'decision' => 'rejected', 'rejection_reason' => 'Invalid trx ID',
            ])->assertOk()->assertJsonPath('payment_status', 'awaiting_payment')->assertJsonPath('advance_paid', '0.00');

        // Submit valid proof and verify as Admin -> advance_paid=300.00, due=1480.00, cod_collectible=1480.00.
        $sub2Id = (int) $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/payments", [
            'method' => 'bkash', 'reference' => 'TRX-OK', 'submitted_amount' => 300,
        ])->assertCreated()->json('id');

        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/payments/{$sub2Id}/verify", ['decision' => 'verified'])
            ->assertOk()
            ->assertJsonPath('payment_status', 'verified')
            ->assertJsonPath('advance_paid', '300.00')
            ->assertJsonPath('due_amount', '1480.00')
            ->assertJsonPath('cod_collectible', '1480.00');

        // Double-verify rejected 422; order confirm now succeeds.
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/payments/{$sub2Id}/verify", ['decision' => 'verified'])->assertUnprocessable();
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$oid}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
    }

    public function test_os05_os10_p07_cancel_only_slot_boundary_delete_405_and_cross_tenant_isolation(): void
    {
        $a = $this->seedTenantFixture('can1');
        $b = $this->seedTenantFixture('can2');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'can-shop-2']);
        $staff1 = $this->makeScopedMember($a['tenant']->id, $a['shop']->id, 'staff', 'staff-can@example.test');

        ConversationSlot::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'slot_key' => 'selected_product', 'slot_value' => ['id' => $a['product']->id], 'provenance' => 'customer_provided',
        ]);

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);

        // P07: DELETE order returns 405 Method Not Allowed.
        $this->deleteJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}")->assertStatus(405);

        // Cancel clears active conversation slots & writes authoritative _post_cancel_boundary.
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/cancel", ['cancellation_reason' => 'Customer changed mind'])
            ->assertOk()
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('cancellation_reason', 'Customer changed mind');

        $this->assertFalse(ConversationSlot::query()->where('conversation_id', $a['conversation']->id)->where('slot_key', 'selected_product')->exists());
        $this->assertTrue(ConversationSlot::query()->where('conversation_id', $a['conversation']->id)->where('slot_key', '_post_cancel_boundary')->exists());

        // Terminal CANCELLED blocks confirm, double-cancel, and payment proof (422).
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/confirm")->assertUnprocessable();
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/cancel", ['cancellation_reason' => 'Again'])->assertUnprocessable();
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/payments", ['method' => 'bkash'])->assertUnprocessable();

        // Tenant A cannot create order referencing Tenant B's product (422).
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders", [
            'conversation_id' => $a['conversation']->id, 'idempotency_key' => 'cross-prod',
            'customer_name' => 'X', 'phone' => '01711111111', 'delivery_address' => 'Dhaka',
            'payment_method' => 'cod', 'items' => [['product_id' => $b['product']->id, 'quantity' => 1]],
        ])->assertUnprocessable();

        // OS-10: Tenant B & out-of-scope Staff denied 404 on Shop 1 / Shop 2 orders.
        $this->actingAs($b['user'])->withSession(['active_tenant_id' => $b['tenant']->id]);
        $this->getJson("/merchant/shops/{$a['shop']->id}/orders")->assertNotFound();
        $this->getJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}")->assertNotFound();
        $this->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/cancel", ['cancellation_reason' => 'Hack'])->assertNotFound();

        $this->actingAs($staff1)->withSession(['active_tenant_id' => $a['tenant']->id]);
        $this->getJson("/merchant/shops/{$shop2->id}/orders")->assertNotFound();
    }

    private function makeScopedMember(int $tenantId, int $shopId, string $role, string $email): User
    {
        $user = User::query()->create(['name' => ucfirst($role), 'email' => $email, 'password' => 'secret1234']);
        $scopeType = $role === 'admin' ? 'tenant' : 'shop';
        $mem = TenantMembership::query()->create([
            'tenant_id' => $tenantId, 'user_id' => $user->id, 'role' => $role, 'scope_type' => $scopeType,
        ]);
        if ($scopeType === 'shop') {
            MembershipShopScope::query()->create([
                'tenant_id' => $tenantId, 'membership_id' => $mem->id, 'shop_id' => $shopId,
            ]);
        }

        return $user;
    }
}
