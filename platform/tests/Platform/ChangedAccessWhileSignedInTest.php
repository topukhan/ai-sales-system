<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;
use Tests\Support\RequestProcess;

/** Each person stays signed in with the same session. Their next request is judged by the rights they have now. */
class ChangedAccessWhileSignedInTest extends PlatformTestCase
{
    /** @var array<string, mixed> */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->seedTenantFixture('live');
    }

    public function test_a_removed_member_is_denied_from_the_next_request_on(): void
    {
        $member = $this->member($this->a['tenant']->id, 'member', 'staff');
        $orders = "/merchant/shops/{$this->a['shop']->id}/orders";
        $this->logIn($member);
        $this->getJson($orders)->assertOk();

        $this->ownerSends('DELETE', "/merchant/memberships/{$member->id}");

        $this->getJson($orders)->assertForbidden();
        $this->postJson("{$orders}/{$this->a['order']->id}/confirm")->assertForbidden();
        $this->assertSame('pending', $this->a['order']->fresh()->status);
        $this->postJson('/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id])->assertNotFound();
    }

    public function test_a_demoted_admin_loses_admin_rights_and_keeps_staff_rights(): void
    {
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin');
        $shop = "/merchant/shops/{$this->a['shop']->id}";
        $this->logIn($admin);
        $this->getJson('/merchant/audit-logs')->assertOk();
        $this->putJson("{$shop}/policy", ['refund_policy_text' => 'Old'])->assertOk();

        $this->ownerSends('PATCH', "/merchant/memberships/{$admin->id}", ['role' => 'staff', 'scope_type' => 'tenant']);

        $this->getJson('/merchant/audit-logs')->assertForbidden();
        $this->putJson("{$shop}/policy", ['refund_policy_text' => 'New'])->assertForbidden();
        $this->patchJson("/merchant/memberships/{$admin->id}", ['role' => 'admin', 'scope_type' => 'tenant'])->assertForbidden();
        $this->getJson("{$shop}/orders")->assertOk();
        $this->assertDatabaseHas('shop_policies', ['shop_id' => $this->a['shop']->id, 'refund_policy_text' => 'Old']);
    }

    public function test_a_staff_member_moved_to_another_shop_sees_only_the_new_one(): void
    {
        $second = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff', 'shop', [$this->a['shop']->id]);
        $this->logIn($staff);
        $this->getJson("/merchant/shops/{$this->a['shop']->id}/orders")->assertOk();
        $this->getJson("/merchant/shops/{$second->id}/orders")->assertNotFound();

        $this->ownerSends('PATCH', "/merchant/memberships/{$staff->id}", ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$second->id]]);

        $this->getJson("/merchant/shops/{$this->a['shop']->id}/orders")->assertNotFound();
        $this->getJson("/merchant/shops/{$second->id}/orders")->assertOk();
    }

    private function logIn(TenantMembership $membership): void
    {
        $this->post('/login', ['email' => $membership->user->email, 'password' => 'secret1234'])->assertRedirect('/');
        $this->postJson('/merchant/tenant/switch', ['tenant_id' => $membership->tenant_id])->assertOk();
    }

    /**
     * In a process of its own, so the member's session is never touched.
     *
     * @param  array<string, mixed>  $data
     */
    private function ownerSends(string $method, string $uri, array $data = []): void
    {
        $answer = (new RequestProcess($this->a['user'], [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            [$method, $uri, $data],
        ]))->answer();

        $this->assertLessThan(300, $answer['status'], $answer['body']);
    }
}
