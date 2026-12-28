<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class BusinessCreationTest extends PlatformTestCase
{
    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->person = $this->person('founder');
    }

    public function test_a_person_creates_a_business_with_its_first_shop_and_becomes_the_owner(): void
    {
        $response = $this->signIn($this->person)->create(['name' => 'Rupa Fashion', 'shop_name' => 'Rupa Dhaka'])->assertCreated();

        $tenant = Tenant::query()->sole();
        $shop = Shop::query()->sole();
        $response->assertExactJson(['tenant_id' => $tenant->id, 'shop_id' => $shop->id]);
        $this->assertSame(['Rupa Fashion', 'Rupa Dhaka', $tenant->id], [$tenant->name, $shop->name, (int) $shop->tenant_id]);

        $membership = TenantMembership::query()->sole();
        $this->assertSame(
            [$tenant->id, $this->person->id, 'owner', 'tenant'],
            [(int) $membership->tenant_id, (int) $membership->user_id, $membership->role, $membership->scope_type],
        );

        $row = AuditLog::query()->sole();
        $this->assertSame(
            ['tenant.created', 'tenant', $tenant->id, $tenant->id, $this->person->id],
            [$row->event, $row->subject_type, (int) $row->subject_id, (int) $row->tenant_id, (int) $row->actor_id],
        );
        $this->assertSame(['shop_id' => $shop->id], $row->metadata);

        // The new business is the active one, so the owner can go straight on.
        $this->getJson("/merchant/shops/{$shop->id}/setup")->assertOk();
    }

    public function test_sending_the_same_form_again_answers_with_the_same_business(): void
    {
        $key = (string) Str::uuid();
        $first = $this->signIn($this->person)->create(['submission_key' => $key])->assertCreated();
        $second = $this->create(['submission_key' => $key, 'name' => 'Edited'])->assertOk();

        $this->assertSame($first->json(), $second->json());
        $this->assertSame([1, 1, 1, 1], [Tenant::query()->count(), Shop::query()->count(), TenantMembership::query()->count(), AuditLog::query()->count()]);
    }

    public function test_the_key_of_another_person_opens_nothing(): void
    {
        $key = (string) Str::uuid();
        $first = $this->signIn($this->person)->create(['submission_key' => $key])->assertCreated();
        $second = $this->signIn($this->person('other'))->create(['submission_key' => $key])->assertCreated();

        $this->assertNotSame($first->json('tenant_id'), $second->json('tenant_id'));
        $this->assertSame($second->json(), $this->create(['submission_key' => $key])->assertOk()->json());
        $this->assertSame(2, Tenant::query()->count());
    }

    public function test_the_same_form_does_not_let_a_removed_person_back_in(): void
    {
        $key = (string) Str::uuid();
        $first = $this->signIn($this->person)->create(['submission_key' => $key])->assertCreated();
        TenantMembership::query()->where('user_id', $this->person->id)->delete();

        $this->signIn($this->person)->create(['submission_key' => $key])->assertNotFound();
        $this->getJson("/merchant/shops/{$first->json('shop_id')}/setup")->assertForbidden();
    }

    public function test_one_person_can_own_several_businesses_and_switch_between_them(): void
    {
        $first = $this->signIn($this->person)->create()->assertCreated()->json();
        $second = $this->create()->assertCreated()->json();
        $foreign = $this->seedTenantFixture('foreign');
        $this->assertNotSame($first['tenant_id'], $second['tenant_id']);

        $this->getJson("/merchant/shops/{$second['shop_id']}/setup")->assertOk();
        $this->getJson("/merchant/shops/{$first['shop_id']}/setup")->assertNotFound();

        $this->postJson('/merchant/tenant/switch', ['tenant_id' => $first['tenant_id']])->assertOk();
        $this->getJson("/merchant/shops/{$first['shop_id']}/setup")->assertOk();
        $this->getJson("/merchant/shops/{$second['shop_id']}/setup")->assertNotFound();

        $this->postJson('/merchant/tenant/switch', ['tenant_id' => $foreign['tenant']->id])->assertNotFound();
        $this->getJson("/merchant/shops/{$first['shop_id']}/setup")->assertOk();
    }

    public function test_the_server_makes_the_slugs(): void
    {
        $this->signIn($this->person);
        foreach (['Same Name', 'Same Name', 'আমার দোকান', '***', str_repeat('Long name ', 19)] as $name) {
            $this->create(['name' => $name, 'shop_name' => $name, 'slug' => 'chosen-by-the-browser'])->assertCreated();
        }

        foreach ([Tenant::query()->pluck('slug'), Shop::query()->pluck('slug')] as $slugs) {
            $this->assertCount(5, $slugs->unique());
            foreach ($slugs as $slug) {
                $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)+$/', $slug);
                $this->assertStringNotContainsString('chosen', $slug);
            }
        }
    }

    public function test_a_second_shop_gets_its_own_slug_and_an_audit_row(): void
    {
        $tenantId = $this->signIn($this->person)->create()->json('tenant_id');

        $shopId = $this->postJson('/merchant/shops', ['name' => 'Chattogram', 'slug' => 'chosen-by-the-browser'])->assertCreated()->json('id');

        $this->assertStringStartsWith('chattogram-', (string) Shop::query()->whereKey($shopId)->value('slug'));
        $row = AuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame(['shop.created', $shopId, $tenantId, $shopId], [$row->event, (int) $row->subject_id, (int) $row->tenant_id, (int) $row->shop_id]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badInput(): array
    {
        return [
            'no business name' => [['name' => ' '], 'name'],
            'no shop name' => [['shop_name' => ''], 'shop_name'],
            'name too long' => [['name' => str_repeat('x', 192)], 'name'],
            'no submission key' => [['submission_key' => null], 'submission_key'],
            'submission key is not a UUID' => [['submission_key' => 'again'], 'submission_key'],
        ];
    }

    #[DataProvider('badInput')]
    public function test_bad_input_creates_nothing(array $input, string $field): void
    {
        $this->signIn($this->person)->create($input)->assertUnprocessable()->assertJsonValidationErrorFor($field);

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_without_the_audit_row_nothing_is_created(): void
    {
        $this->signIn($this->person);
        $before = $this->databaseChecksum();
        AuditLog::creating(fn () => throw new RuntimeException('Audit is down.'));

        $this->create()->assertServerError();

        $this->assertSame($before, $this->databaseChecksum());
        $this->getJson('/merchant/audit-logs')->assertForbidden();
    }

    public function test_creating_businesses_is_limited_per_person(): void
    {
        config()->set('rate_limits.tenant_create', 2);
        $this->signIn($this->person);

        $this->create()->assertCreated();
        $this->create()->assertCreated();
        $this->create()->assertTooManyRequests();
        $this->signIn($this->person('other'))->create()->assertCreated();
    }

    /** @param  array<string, mixed>  $input */
    private function create(array $input = []): TestResponse
    {
        return $this->postJson('/merchant/tenants', $input + ['name' => 'Business', 'shop_name' => 'Shop', 'submission_key' => (string) Str::uuid()]);
    }
}
