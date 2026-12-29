<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class TeamChangeTest extends PlatformTestCase
{
    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function waysToLoseTheLastOwner(): array
    {
        return [
            'becomes admin' => ['PATCH', ['role' => 'admin', 'scope_type' => 'tenant'], 'change_access'],
            'becomes staff' => ['PATCH', ['role' => 'staff', 'scope_type' => 'tenant'], 'change_access'],
            'leaves' => ['DELETE', [], 'remove'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('waysToLoseTheLastOwner')]
    public function test_the_last_owner_cannot_be_demoted_or_removed(string $method, array $data, string $attempt): void
    {
        $a = $this->seedTenantFixture('last');
        $this->seedTenantFixture('other'); // Another tenant's owner does not count.
        $this->member($a['tenant']->id, 'admin', 'admin');
        $uri = "/merchant/memberships/{$a['membership']->id}";

        $this->signIn($a['user'], $a['tenant']->id)->json($method, $uri, $data)
            ->assertUnprocessable()
            ->assertExactJson(['error' => 'A business needs at least one owner. Make someone else an owner first.']);

        $this->assertSame(['owner', 'tenant'], array_values($a['membership']->fresh()->only(['role', 'scope_type'])));
        $row = AuditLog::query()->sole();
        $this->assertSame(['membership.change_rejected', 'user', $a['user']->id, 'membership', $a['membership']->id], [$row->event, $row->actor_type, $row->actor_id, $row->subject_type, $row->subject_id]);
        $this->assertEquals(['user_id' => $a['user']->id, 'reason' => 'last_owner', 'attempt' => $attempt], $row->metadata);

        // With a second owner the same request works.
        $this->member($a['tenant']->id, 'second-owner', 'owner');
        $this->json($method, $uri, $data)->assertSuccessful();
    }

    public function test_the_last_owner_can_still_be_saved_as_owner(): void
    {
        $a = $this->seedTenantFixture('same');

        $this->signIn($a['user'], $a['tenant']->id)
            ->patchJson("/merchant/memberships/{$a['membership']->id}", ['role' => 'owner', 'scope_type' => 'tenant'])->assertOk();

        $this->assertSame(0, AuditLog::query()->count(), 'Nothing changed, so nothing is recorded.');
    }

    public function test_removing_a_member_unassigns_their_chats_and_keeps_everything_they_did(): void
    {
        $a = $this->seedTenantFixture('hist');
        $b = $this->seedTenantFixture('else');
        $leaving = $this->member($a['tenant']->id, 'leaving', 'admin');
        $user = $leaving->user;
        TenantMembership::query()->create(['tenant_id' => $b['tenant']->id, 'user_id' => $user->id, 'role' => 'staff', 'scope_type' => 'tenant']);
        $b['conversation']->update(['assigned_user_id' => $user->id]);
        $shop = "/merchant/shops/{$a['shop']->id}";
        $chat = "{$shop}/inbox/conversations/{$a['conversation']->id}";

        $this->signIn($user, $a['tenant']->id);
        $this->patchJson("{$chat}/assign", ['assigned_user_id' => $user->id])->assertOk();
        $this->patchJson("{$chat}/status", ['status' => 'human'])->assertOk();
        $message = $this->postJson("{$chat}/replies", ['body' => 'Hello'])->assertCreated()->json('id');
        $this->putJson("{$shop}/policy", ['refund_policy_text' => '7 days'])->assertOk();
        $payment = $this->postJson("{$shop}/orders/{$a['order']->id}/payments", ['method' => 'bkash'])->assertCreated()->json('id');
        $this->postJson("{$shop}/orders/{$a['order']->id}/payments/{$payment}/verify", ['verified_amount' => '10'])->assertOk();
        $past = AuditLog::query()->where('actor_id', $user->id)->orderBy('id')->get()->toArray();
        $this->assertGreaterThanOrEqual(5, count($past));

        $this->signIn($a['user'], $a['tenant']->id)->deleteJson("/merchant/memberships/{$leaving->id}")->assertNoContent();

        $this->assertFalse(TenantMembership::query()->whereKey($leaving->id)->exists());
        $this->assertNull($a['conversation']->fresh()->assigned_user_id);
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);
        $this->assertSame($user->id, Message::query()->findOrFail($message)->metadata['sent_by_user_id']);
        $this->assertSame($user->id, ShopPolicy::query()->sole()->updated_by_user_id);
        $this->assertSame($user->id, OrderPaymentSubmission::query()->findOrFail($payment)->verified_by_user_id);
        $this->assertSame($past, AuditLog::query()->where('actor_id', $user->id)->orderBy('id')->get()->toArray());
        $this->assertSame($user->id, $b['conversation']->fresh()->assigned_user_id, 'Their work for another business is untouched.');

        $row = AuditLog::query()->where('event', 'membership.removed')->sole();
        $this->assertSame($a['user']->id, $row->actor_id);
        $this->assertEquals(['user_id' => $user->id, 'role' => 'admin', 'unassigned_conversations' => 1], $row->metadata);
    }

    public function test_a_changed_role_or_shop_is_recorded_with_the_old_and_the_new_access(): void
    {
        $a = $this->seedTenantFixture('chg');
        $second = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $staff = $this->member($a['tenant']->id, 'staff', 'staff', 'shop', [$a['shop']->id]);

        $this->signIn($a['user'], $a['tenant']->id)
            ->patchJson("/merchant/memberships/{$staff->id}", ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$second->id]])
            ->assertOk()->assertJsonPath('shop_scopes.0.shop_id', $second->id)->assertJsonCount(1, 'shop_scopes');

        $row = AuditLog::query()->sole();
        $this->assertSame(['membership.access_changed', $a['user']->id, $staff->id], [$row->event, $row->actor_id, $row->subject_id]);
        $this->assertEquals([
            'user_id' => $staff->user_id,
            'from' => ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$a['shop']->id]],
            'to' => ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$second->id]],
            'unassigned_conversations' => 0,
        ], $row->metadata);
    }

    public function test_moving_a_member_to_another_shop_unassigns_only_the_chats_they_can_no_longer_see(): void
    {
        $a = $this->seedTenantFixture('move');
        $shopId = (int) $a['shop']->id;
        $otherShopId = (int) Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Second shop', 'slug' => 'second-shop'])->id;
        $staff = $this->member($a['tenant']->id, 'moving', 'staff', 'multi_shop', [$shopId, $otherShopId]);
        $this->signIn($a['user'], $a['tenant']->id);
        $this->patchJson("/merchant/shops/{$shopId}/inbox/conversations/{$a['conversation']->id}/assign", ['assigned_user_id' => $staff->user_id])->assertOk();

        $this->patchJson("/merchant/memberships/{$staff->id}", ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$shopId]])->assertOk();
        $this->assertSame($staff->user_id, $a['conversation']->fresh()->assigned_user_id, 'They can still see this chat.');

        $this->patchJson("/merchant/memberships/{$staff->id}", ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$otherShopId]])->assertOk();
        $this->assertNull($a['conversation']->fresh()->assigned_user_id);
        $counts = AuditLog::query()->where('event', 'membership.access_changed')->orderBy('id')->get()->pluck('metadata.unassigned_conversations')->all();
        $this->assertSame([0, 1], $counts);
    }

    public function test_an_admin_cannot_make_anybody_an_owner(): void
    {
        $a = $this->seedTenantFixture('up');
        $admin = $this->member($a['tenant']->id, 'admin', 'admin');
        $staff = $this->member($a['tenant']->id, 'staff', 'staff');
        $before = $this->databaseChecksum();
        $this->signIn($admin->user, $a['tenant']->id);

        foreach ([$admin, $staff] as $target) {
            $this->patchJson("/merchant/memberships/{$target->id}", ['role' => 'owner', 'scope_type' => 'tenant'])->assertForbidden();
        }

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_an_invalid_role_scope_or_shop_changes_nothing(): void
    {
        $a = $this->seedTenantFixture('bad');
        $b = $this->seedTenantFixture('foreign');
        $staff = $this->member($a['tenant']->id, 'staff', 'staff', 'shop', [$a['shop']->id]);
        $before = $this->databaseChecksum();
        $this->signIn($a['user'], $a['tenant']->id);

        foreach ([
            [['role' => 'admin', 'scope_type' => 'shop', 'shop_ids' => [$a['shop']->id]], 422],
            [['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => []], 422],
            [['role' => 'staff', 'scope_type' => 'multi_shop'], 422],
            [['role' => 'manager', 'scope_type' => 'tenant'], 422],
            [['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$b['shop']->id]], 404],
        ] as [$data, $status]) {
            $this->patchJson("/merchant/memberships/{$staff->id}", $data)->assertStatus($status);
        }

        $this->assertSame($before, $this->databaseChecksum());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function accessChanges(): array
    {
        return [
            'role change' => ['PATCH', ['role' => 'staff', 'scope_type' => 'tenant']],
            'removal' => ['DELETE', []],
        ];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('accessChanges')]
    public function test_nothing_changes_when_the_audit_row_cannot_be_written(string $method, array $data): void
    {
        $a = $this->seedTenantFixture('aud');
        $admin = $this->member($a['tenant']->id, 'admin', 'admin');
        $a['conversation']->update(['assigned_user_id' => $admin->user_id]);
        $before = $this->databaseChecksum();
        AuditLog::creating(fn () => throw new RuntimeException('Audit is down.'));

        $this->signIn($a['user'], $a['tenant']->id)->json($method, "/merchant/memberships/{$admin->id}", $data)->assertServerError();

        $this->assertSame($before, $this->databaseChecksum());
        $this->assertSame(0, DB::transactionLevel());
    }
}
