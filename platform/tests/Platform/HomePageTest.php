<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;

/** What the first page hands to the browser for each kind of visitor. */
class HomePageTest extends PlatformTestCase
{
    /** @var array<string, mixed> */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->a = $this->seedTenantFixture('home');
    }

    public function test_a_signed_out_visitor_is_sent_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_a_person_without_a_business_can_only_create_one(): void
    {
        $props = $this->signIn($this->person('new'))->props();

        $this->assertSame(['businesses' => [], 'active' => null, 'shops' => []], array_intersect_key($props, array_flip(['businesses', 'active', 'shops'])));
        $this->assertStringNotContainsString('Tenant home', (string) json_encode($props));
    }

    public function test_the_only_business_of_a_person_is_opened(): void
    {
        $props = $this->signIn($this->a['user'])->props();

        $this->assertSame([['id' => $this->a['tenant']->id, 'name' => 'Tenant home', 'role' => 'owner']], $props['businesses']);
        $this->assertSame(['id' => $this->a['tenant']->id, 'role' => 'owner', 'can_manage' => true], $props['active']);
        $this->assertSame([['id' => $this->a['shop']->id, 'name' => 'Shop home']], $props['shops']);
        $this->getJson("/merchant/shops/{$this->a['shop']->id}/setup")->assertOk();
    }

    public function test_a_person_with_several_businesses_chooses(): void
    {
        $b = $this->seedTenantFixture('second');
        $this->join($this->a['user'], $b['tenant']->id, 'staff');

        $props = $this->signIn($this->a['user'])->props();
        $this->assertSame([$this->a['tenant']->id, $b['tenant']->id], array_column($props['businesses'], 'id'));
        $this->assertSame([null, []], [$props['active'], $props['shops']]);

        $this->postJson('/merchant/tenant/switch', ['tenant_id' => $b['tenant']->id])->assertOk();
        $props = $this->props();
        $this->assertSame(['id' => $b['tenant']->id, 'role' => 'staff', 'can_manage' => false], $props['active']);
        $this->assertSame([$b['shop']->id], array_column($props['shops'], 'id'));
    }

    public function test_staff_see_only_their_own_shops(): void
    {
        $second = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff', 'shop', [$second->id]);

        $props = $this->signIn($staff->user)->props();

        $this->assertFalse($props['active']['can_manage']);
        $this->assertSame([['id' => $second->id, 'name' => 'Second']], $props['shops']);
    }

    public function test_a_business_the_person_no_longer_belongs_to_is_not_shown(): void
    {
        $b = $this->seedTenantFixture('second');
        $membership = $this->join($this->a['user'], $b['tenant']->id, 'admin');
        $this->signIn($this->a['user'], $b['tenant']->id);
        $this->assertSame($b['tenant']->id, $this->props()['active']['id']);

        $membership->delete();

        $this->assertSame($this->a['tenant']->id, $this->props()['active']['id']);
        $this->assertStringNotContainsString('second', (string) json_encode($this->props()));
    }

    public function test_the_team_list_names_the_people_of_this_business_only(): void
    {
        $this->seedTenantFixture('second');
        $this->member($this->a['tenant']->id, 'helper', 'staff');

        $people = $this->signIn($this->a['user'], $this->a['tenant']->id)->getJson('/merchant/memberships')->assertOk()->json('data.*.user');

        $this->assertSame(['Owner home', 'helper'], array_column($people, 'name'));
        $this->assertSame(['id', 'name', 'email'], array_keys($people[0]));
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        return $this->get('/')->assertOk()->viewData('props');
    }

    private function join(User $user, int $tenantId, string $role): TenantMembership
    {
        return TenantMembership::query()->create(['tenant_id' => $tenantId, 'user_id' => $user->id, 'role' => $role, 'scope_type' => 'tenant']);
    }
}
