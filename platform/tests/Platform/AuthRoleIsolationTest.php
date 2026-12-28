<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\JobTenantContext;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use App\Domain\Tenancy\Jobs\TenantAwareJob;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class AuthRoleIsolationTest extends PlatformTestCase
{
    public function test_nt01_unauthenticated_and_missing_session_tenant_fail_closed(): void
    {
        $a = $this->seedTenantFixture('nt1');

        // NT-01: unauthenticated -> 401
        $this->getJson("/merchant/shops/{$a['shop']->id}/products")->assertUnauthorized();
        $this->getJson('/merchant/audit-logs')->assertUnauthorized();

        // Missing session('active_tenant_id') MUST fail closed (403) — ZERO implicit first() fallback!
        $this->actingAs($a['user'])->getJson("/merchant/shops/{$a['shop']->id}/products")->assertForbidden();
        $this->actingAs($a['user'])->getJson('/merchant/audit-logs')->assertForbidden();

        // Default-deny Gate on unknown ability
        $this->assertFalse(Gate::forUser($a['user'])->allows('nonexistent.ability'));
    }

    public function test_nt02_and_nt03_cross_tenant_denied_404_and_client_tenant_tampering_ignored(): void
    {
        $a = $this->seedTenantFixture('nt2a');
        $b = $this->seedTenantFixture('nt2b');

        $subB = OrderPaymentSubmission::query()->create([
            'tenant_id' => $b['tenant']->id, 'shop_id' => $b['shop']->id, 'order_id' => $b['order']->id, 'method' => 'bkash',
        ]);

        // Tenant A Owner attempting to switch to Tenant B -> 404 (no existence leak)
        $this->actingAs($a['user'])->postJson('/merchant/tenant/switch', ['tenant_id' => $b['tenant']->id])->assertNotFound();

        // Verified switch to Tenant A succeeds
        $this->actingAs($a['user'])->postJson('/merchant/tenant/switch', ['tenant_id' => $a['tenant']->id])->assertOk();

        // NT-02: Tenant A Owner accessing Tenant B shop/conversation/order/payment -> 404
        $asA = $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);
        $asA->getJson("/merchant/shops/{$b['shop']->id}")->assertNotFound();
        $asA->getJson("/merchant/shops/{$b['shop']->id}/products")->assertNotFound();
        $asA->getJson("/merchant/shops/{$b['shop']->id}/conversations/{$b['conversation']->id}")->assertNotFound();
        $asA->getJson("/merchant/shops/{$a['shop']->id}/conversations/{$b['conversation']->id}")->assertNotFound();
        $asA->getJson("/merchant/shops/{$a['shop']->id}/orders/{$b['order']->id}")->assertNotFound();
        $asA->postJson("/merchant/shops/{$a['shop']->id}/orders/{$b['order']->id}/payments/{$subB->id}/verify")->assertNotFound();

        // NT-03: Forged client tenant_id / shop_id in POST body is ignored; server context wins
        $res = $asA->postJson("/merchant/shops/{$a['shop']->id}/products", [
            'name' => 'Server Bound', 'price' => 500, 'tenant_id' => $b['tenant']->id, 'shop_id' => $b['shop']->id,
        ])->assertCreated();
        $res->assertJsonPath('tenant_id', $a['tenant']->id)->assertJsonPath('shop_id', $a['shop']->id);

        // Tampered session('active_tenant_id') pointing to Tenant B -> fail closed 403
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $b['tenant']->id])
            ->getJson("/merchant/shops/{$b['shop']->id}/products")->assertForbidden();
    }

    public function test_nt04_and_nt05_staff_shop_scope_idor_404_and_privileged_actions_403(): void
    {
        $a = $this->seedTenantFixture('s1');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'shop-s2']);
        $ch2 = Channel::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $shop2->id, 'type' => 'whatsapp', 'name' => 'WA2', 'external_identifier' => 'wa-s2',
        ]);
        $id2 = ChannelIdentity::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $shop2->id, 'channel_id' => $ch2->id, 'external_user_id' => 'wa-u2',
        ]);
        $conv2 = Conversation::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $shop2->id, 'channel_id' => $ch2->id, 'channel_identity_id' => $id2->id,
        ]);
        $ord2 = Order::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $shop2->id, 'conversation_id' => $conv2->id,
            'idempotency_key' => 'k-s2', 'subtotal' => '200.00', 'grand_total' => '200.00', 'due_amount' => '200.00',
            'payment_method' => 'cod', 'customer_name' => 'B', 'normalized_phone' => '+8801711000002', 'delivery_address' => 'CTG',
        ]);
        $sub1 = OrderPaymentSubmission::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'order_id' => $a['order']->id, 'method' => 'bkash',
        ]);

        // Create Staff assigned strictly to shop1 (ScopeType::Shop)
        $staffUser = User::query()->create(['name' => 'Staff 1', 'email' => 'staff1@example.test', 'password' => 'secret1234']);
        $staffMem = TenantMembership::query()->create([
            'tenant_id' => $a['tenant']->id, 'user_id' => $staffUser->id, 'role' => 'staff', 'scope_type' => 'shop',
        ]);
        MembershipShopScope::query()->create([
            'tenant_id' => $a['tenant']->id, 'membership_id' => $staffMem->id, 'shop_id' => $a['shop']->id,
        ]);

        $asStaff = $this->actingAs($staffUser)->withSession(['active_tenant_id' => $a['tenant']->id]);

        // Allowed in assigned shop1: read catalog, inbox conversation, order
        $asStaff->getJson("/merchant/shops/{$a['shop']->id}/products")->assertOk();
        $asStaff->getJson("/merchant/shops/{$a['shop']->id}/conversations/{$a['conversation']->id}")->assertOk();
        $asStaff->getJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}")->assertOk();

        // NT-04: Cross-shop IDOR on unassigned sibling shop2 -> 404 (both direct & nested via shop1 URL!)
        $asStaff->getJson("/merchant/shops/{$shop2->id}/products")->assertNotFound();
        $asStaff->getJson("/merchant/shops/{$shop2->id}/conversations/{$conv2->id}")->assertNotFound();
        $asStaff->getJson("/merchant/shops/{$a['shop']->id}/conversations/{$conv2->id}")->assertNotFound();
        $asStaff->getJson("/merchant/shops/{$a['shop']->id}/orders/{$ord2->id}")->assertNotFound();

        // NT-05: Staff denied 403 on secrets, channels, product_sources, policies, catalog write, payment verify, team, audit, shop create
        $asStaff->putJson("/merchant/shops/{$a['shop']->id}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-k'])->assertForbidden();
        $asStaff->postJson("/merchant/shops/{$a['shop']->id}/channels", ['type' => 'website', 'name' => 'W', 'external_identifier' => 'w-1'])->assertForbidden();
        $asStaff->postJson("/merchant/shops/{$a['shop']->id}/product-sources", ['name' => 'S', 'authority_mode' => 'internal'])->assertForbidden();
        $asStaff->putJson("/merchant/shops/{$a['shop']->id}/policy", ['refund_policy_text' => '7 days'])->assertForbidden();
        $asStaff->postJson("/merchant/shops/{$a['shop']->id}/products", ['name' => 'X', 'price' => 10])->assertForbidden();
        $asStaff->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/payments/{$sub1->id}/verify")->assertForbidden();
        $asStaff->getJson('/merchant/memberships')->assertForbidden();
        $asStaff->getJson('/merchant/audit-logs')->assertForbidden();
        $asStaff->postJson('/merchant/shops', ['name' => 'New', 'slug' => 'new-shop'])->assertForbidden();

        // P07: DELETE order -> 405 for BOTH Staff and Owner
        $asStaff->deleteJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}")->assertStatus(405);
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->deleteJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}")->assertStatus(405);
    }

    public function test_nt06_admin_delegated_management_cannot_touch_owner_or_delete_tenant(): void
    {
        $a = $this->seedTenantFixture('adm');
        $adminUser = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret1234']);
        TenantMembership::query()->create([
            'tenant_id' => $a['tenant']->id, 'user_id' => $adminUser->id, 'role' => 'admin', 'scope_type' => 'tenant',
        ]);
        $extraUser = User::query()->create(['name' => 'StaffNew', 'email' => 'staffnew@example.test', 'password' => 'secret1234']);
        $sub = OrderPaymentSubmission::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'order_id' => $a['order']->id, 'method' => 'bkash',
        ]);

        $asAdmin = $this->actingAs($adminUser)->withSession(['active_tenant_id' => $a['tenant']->id]);

        // Admin ALLOWED on delegated actions (payment verify, policy, secrets, creating Staff with shop scope)
        $asAdmin->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/payments/{$sub->id}/verify")->assertOk();
        $asAdmin->putJson("/merchant/shops/{$a['shop']->id}/policy", ['refund_policy_text' => '3 days', 'handoff_timeout_minutes' => 10])->assertOk();
        $asAdmin->postJson('/merchant/memberships', [
            'user_id' => $extraUser->id, 'role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$a['shop']->id],
        ])->assertCreated();

        // NT-06: Admin DENIED 403 on deleting tenant, creating Owner, or updating/deleting Owner membership
        $asAdmin->deleteJson('/merchant/tenant')->assertForbidden();
        $asAdmin->postJson('/merchant/memberships', [
            'user_id' => $extraUser->id, 'role' => 'owner', 'scope_type' => 'tenant',
        ])->assertForbidden();
        $asAdmin->patchJson("/merchant/memberships/{$a['membership']->id}", [
            'role' => 'staff', 'scope_type' => 'tenant',
        ])->assertForbidden();
        $asAdmin->deleteJson("/merchant/memberships/{$a['membership']->id}")->assertForbidden();

        // Owner ALLOWED on tenant delete check
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->deleteJson('/merchant/tenant')->assertOk();
    }

    public function test_nt07_worker_middleware_clears_context_on_exception_and_aborts_tenant_mismatch(): void
    {
        $a = $this->seedTenantFixture('w1');
        $b = $this->seedTenantFixture('w2');
        $store = new ContextStore;
        $middleware = new EnsureJobTenantContext($store);

        // Job A throws exception -> finally MUST clear ContextStore
        $jobA = new class(new JobTenantContext($a['tenant']->id, $a['shop']->id, 'webhook', 'corr-a')) implements TenantAwareJob
        {
            public function __construct(private readonly JobTenantContext $ctx) {}

            public function jobTenantContext(): JobTenantContext
            {
                return $this->ctx;
            }
        };

        try {
            $middleware->handle($jobA, function () use ($store, $a): void {
                $this->assertSame($a['tenant']->id, $store->requireTenant()->tenantId);
                throw new RuntimeException('Simulated failure');
            });
            $this->fail('Expected simulated exception.');
        } catch (RuntimeException) {
            $this->assertNull($store->tenant(), 'TenantContext MUST be cleared in finally after exception.');
            $this->assertNull($store->shop(), 'ShopContext MUST be cleared in finally after exception.');
        }

        // Mismatched entity (Tenant A job referencing Tenant B order) -> aborted, zero execution, audited
        $executed = false;
        $mismatchJob = new class(new JobTenantContext($a['tenant']->id, $a['shop']->id, 'webhook', 'corr-mismatch', 'orders', $b['order']->id)) implements TenantAwareJob
        {
            public function __construct(private readonly JobTenantContext $ctx) {}

            public function jobTenantContext(): JobTenantContext
            {
                return $this->ctx;
            }
        };

        $middleware->handle($mismatchJob, function () use (&$executed): void {
            $executed = true;
        });

        $this->assertFalse($executed, 'Mismatched cross-tenant job MUST abort with zero execution.');
        $this->assertNull($store->tenant());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'job.tenant_mismatch')->exists());
    }

    public function test_staff_multi_shop_tenant_scope_and_invalid_scope_fail_closed(): void
    {
        $a = $this->seedTenantFixture('ms1');
        $b = $this->seedTenantFixture('ms2');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'ms-shop-2']);
        $shop3 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 3', 'slug' => 'ms-shop-3']);

        // Staff(multi_shop) assigned shop1 + shop2 -> allowed on 1 & 2, 404 on 3, 403 on secrets
        $msUser = User::query()->create(['name' => 'MS Staff', 'email' => 'ms@example.test', 'password' => 'secret1234']);
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson('/merchant/memberships', [
                'user_id' => $msUser->id, 'role' => 'staff', 'scope_type' => 'multi_shop', 'shop_ids' => [$a['shop']->id, $shop2->id],
            ])->assertCreated();

        $this->actingAs($msUser)->withSession(['active_tenant_id' => $a['tenant']->id]);
        $this->getJson("/merchant/shops/{$a['shop']->id}/products")->assertOk();
        $this->getJson("/merchant/shops/{$shop2->id}/products")->assertOk();
        $this->getJson("/merchant/shops/{$shop3->id}/products")->assertNotFound();
        $this->putJson("/merchant/shops/{$a['shop']->id}/secrets", ['provider' => 'gemini', 'api_key' => 'k'])->assertForbidden();

        // Staff(tenant) can read all tenant shops but still denied 403 on secrets/policies
        $tStaff = User::query()->create(['name' => 'Tenant Staff', 'email' => 'ts@example.test', 'password' => 'secret1234']);
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson('/merchant/memberships', [
                'user_id' => $tStaff->id, 'role' => 'staff', 'scope_type' => 'tenant',
            ])->assertCreated();
        $this->actingAs($tStaff)->withSession(['active_tenant_id' => $a['tenant']->id]);
        $this->getJson("/merchant/shops/{$shop3->id}/products")->assertOk();
        $this->putJson("/merchant/shops/{$shop3->id}/policy", ['refund_policy_text' => 'x'])->assertForbidden();

        // Invalid Staff(shop) with 0 assigned shops fails closed (404 on every shop)
        $orphanStaff = User::query()->create(['name' => 'Orphan Staff', 'email' => 'os@example.test', 'password' => 'secret1234']);
        TenantMembership::query()->create([
            'tenant_id' => $a['tenant']->id, 'user_id' => $orphanStaff->id, 'role' => 'staff', 'scope_type' => 'shop',
        ]);
        $this->actingAs($orphanStaff)->withSession(['active_tenant_id' => $a['tenant']->id])
            ->getJson("/merchant/shops/{$a['shop']->id}/products")->assertNotFound();

        // TeamMembershipController rejects Staff(shop) with 2 shops (422) and cross-tenant shop_id (404)
        $u3 = User::query()->create(['name' => 'U3', 'email' => 'u3@example.test', 'password' => 'secret1234']);
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson('/merchant/memberships', [
                'user_id' => $u3->id, 'role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$a['shop']->id, $shop2->id],
            ])->assertUnprocessable();
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson('/merchant/memberships', [
                'user_id' => $u3->id, 'role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$b['shop']->id],
            ])->assertNotFound();
    }
}
