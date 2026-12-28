<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Who gets access through an invitation, and who does not. */
class InvitationTest extends InvitationTestCase
{
    public function test_an_invited_person_gets_access_only_by_accepting(): void
    {
        $person = $this->person('invited');
        $response = $this->invite(['email' => ' Invited@Example.test ', 'role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$this->a['shop']->id]])
            ->assertJsonPath('email', 'invited@example.test')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('email_sent', true);

        $this->signIn($person, $this->a['tenant']->id)->getJson("/merchant/shops/{$this->a['shop']->id}/products")->assertForbidden();
        $this->postJson('/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id])->assertNotFound();
        $this->assertSame(0, TenantMembership::query()->where('user_id', $person->id)->count());

        $this->open($response->json('link'), $person)->postJson('/invitation/accept')
            ->assertOk()->assertExactJson(['tenant_id' => $this->a['tenant']->id, 'role' => 'staff']);

        $this->getJson("/merchant/shops/{$this->a['shop']->id}/products")->assertOk();
        $membership = TenantMembership::query()->where('user_id', $person->id)->sole();
        $this->assertSame(['staff', 'shop'], [$membership->role, $membership->scope_type]);
        $this->assertSame([$this->a['shop']->id], MembershipShopScope::query()->where('membership_id', $membership->id)->pluck('shop_id')->all());
        $this->assertSame($person->id, TenantInvitation::query()->sole()->accepted_by_user_id);
        $this->assertSame(['invitation.created', 'invitation.accepted'], AuditLog::query()->orderBy('id')->pluck('event')->all());
        $this->assertSame([$this->a['user']->id, $person->id], AuditLog::query()->orderBy('id')->pluck('actor_id')->all());
    }

    public function test_a_person_cannot_be_added_by_number(): void
    {
        $person = $this->person('numbered');
        $access = ['user_id' => $person->id, 'role' => 'staff', 'scope_type' => 'tenant'];
        $this->signIn($this->a['user'], $this->a['tenant']->id);

        $this->postJson('/merchant/memberships', $access)->assertStatus(405);
        $this->postJson('/merchant/invitations', $access)->assertUnprocessable()->assertJsonValidationErrors(['user_id', 'email']);
        $this->postJson('/merchant/invitations', $access + ['email' => $person->email])->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
        $this->postJson('/merchant/invitations', ['email' => (string) $person->id] + $access)->assertUnprocessable();

        $this->assertSame(0, TenantInvitation::query()->count());
        $this->assertSame(1, TenantMembership::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function unusable(): array
    {
        return array_combine($cases = [
            'expired', 'used', 'withdrawn', 'unknown', 'never opened', 'another person', 'replaced', 'inviter demoted',
            'inviter removed', 'shop gone',
        ], array_map(fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('unusable')]
    public function test_every_unusable_invitation_gets_the_same_answer_and_gives_no_access(string $case): void
    {
        $person = $this->person('invited');
        $visitor = $case === 'another person' ? $this->person('somebody') : $person;
        $inviter = $this->member($this->a['tenant']->id, 'inviter', 'admin');
        $access = ['email' => $person->email, 'role' => 'admin', 'scope_type' => 'tenant'];
        if ($case === 'shop gone') {
            $shopId = DB::table('shops')->insertGetId(['tenant_id' => $this->a['tenant']->id, 'name' => 'Gone', 'slug' => 'gone']);
            $access = ['email' => $person->email, 'role' => 'staff', 'scope_type' => 'multi_shop', 'shop_ids' => [$this->a['shop']->id, $shopId]];
        }
        $link = $this->invite($access, $inviter->user)->json('link');

        $this->open($case === 'never opened' ? null : ($case === 'unknown' ? '#'.bin2hex(random_bytes(32)) : $link), $visitor);
        match ($case) {
            'expired' => $this->travel(7)->days(),
            'used' => TenantInvitation::query()->update(['accepted_at' => now(), 'accepted_by_user_id' => $person->id]),
            'withdrawn' => TenantInvitation::query()->update(['withdrawn_at' => now()]),
            'replaced' => TenantInvitation::query()->update(['token_hash' => hash('sha256', 'newer')]),
            'inviter demoted' => $inviter->update(['role' => 'staff']),
            'inviter removed' => $inviter->delete(),
            'shop gone' => DB::table('shops')->where('id', $shopId)->delete(),
            default => null,
        };
        $before = $this->databaseChecksum();

        $this->postJson('/invitation/accept')->assertUnprocessable()->assertExactJson(['error' => self::UNUSABLE]);

        $this->assertSame($before, $this->databaseChecksum());
        $this->assertSame(0, TenantMembership::query()->where('user_id', $visitor->id)->count());
    }

    public function test_the_invitation_works_until_the_last_second_of_the_configured_time(): void
    {
        $person = $this->person('invited');
        $this->freezeSecond();
        config(['invitations.expires_in_days' => 3]);
        $link = $this->invite(['email' => $person->email])->json('link');

        $this->travel(3 * 86400 - 1)->seconds();
        $this->open($link, $person)->postJson('/invitation/accept')->assertOk();
    }

    public function test_only_an_owner_can_have_an_owner_invitation_accepted(): void
    {
        $second = $this->member($this->a['tenant']->id, 'second-owner', 'owner');
        $person = $this->person('invited');
        $link = $this->invite(['email' => $person->email, 'role' => 'owner'], $second->user)->json('link');
        $second->update(['role' => 'admin']); // May still manage a team, but not grant this role.

        $this->open($link, $person)->postJson('/invitation/accept')->assertUnprocessable()->assertExactJson(['error' => self::UNUSABLE]);

        $second->update(['role' => 'owner']);
        $this->open($link, $person)->postJson('/invitation/accept')->assertOk()->assertJsonPath('role', 'owner');
    }

    public function test_a_person_who_became_a_member_meanwhile_keeps_the_access_they_have(): void
    {
        $person = $this->person('invited');
        $link = $this->invite(['email' => $person->email, 'role' => 'admin'])->json('link');
        TenantMembership::query()->create(['tenant_id' => $this->a['tenant']->id, 'user_id' => $person->id, 'role' => 'staff', 'scope_type' => 'tenant']);

        $this->open($link, $person)->postJson('/invitation/accept')->assertUnprocessable()->assertExactJson(['error' => self::UNUSABLE]);
        $this->assertSame('staff', TenantMembership::query()->where('user_id', $person->id)->sole()->role);
    }

    public function test_an_accepted_link_cannot_bring_a_removed_person_back(): void
    {
        $person = $this->person('invited');
        $link = $this->invite(['email' => $person->email])->json('link');
        $this->open($link, $person)->postJson('/invitation/accept')->assertOk();
        TenantMembership::query()->where('user_id', $person->id)->delete();

        $this->open($link, $person)->postJson('/invitation/accept')->assertUnprocessable()->assertExactJson(['error' => self::UNUSABLE]);
    }

    public function test_an_admin_cannot_invite_replace_or_withdraw_an_owner(): void
    {
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin');
        $this->invite(['email' => 'boss@example.test', 'role' => 'owner']);
        $id = TenantInvitation::query()->sole()->id;
        $before = $this->databaseChecksum();
        $this->signIn($admin->user, $this->a['tenant']->id);

        $this->postJson('/merchant/invitations', ['email' => 'new@example.test', 'role' => 'owner', 'scope_type' => 'tenant'])->assertForbidden();
        $this->postJson('/merchant/invitations', ['email' => 'boss@example.test', 'role' => 'staff', 'scope_type' => 'tenant'])->assertForbidden();
        $this->deleteJson("/merchant/invitations/{$id}")->assertForbidden();

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_inviting_a_member_is_refused_and_inviting_twice_replaces_the_first_one(): void
    {
        $member = $this->member($this->a['tenant']->id, 'member', 'staff');
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson('/merchant/invitations', ['email' => 'MEMBER@example.test', 'role' => 'admin', 'scope_type' => 'tenant'])
            ->assertUnprocessable()->assertExactJson(['error' => 'This person is already on the team. Change their role instead.']);
        $this->assertSame('staff', $member->fresh()->role);

        $person = $this->person('invited');
        $first = $this->invite(['email' => $person->email, 'role' => 'admin'])->json('link');
        $second = $this->invite(['email' => $person->email, 'role' => 'staff'])->json('link');

        $this->assertSame(1, TenantInvitation::query()->count());
        $this->open($first, $person)->postJson('/invitation/accept')->assertUnprocessable();
        $this->open($second, $person)->postJson('/invitation/accept')->assertOk()->assertJsonPath('role', 'staff');
    }

    public function test_a_withdrawn_invitation_can_be_sent_again(): void
    {
        $person = $this->person('invited');
        $id = $this->invite(['email' => $person->email])->json('id');
        $this->deleteJson("/merchant/invitations/{$id}")->assertNoContent();
        $this->deleteJson("/merchant/invitations/{$id}")->assertUnprocessable();
        $this->getJson('/merchant/invitations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'withdrawn');

        $link = $this->invite(['email' => $person->email])->json('link');
        $this->open($link, $person)->postJson('/invitation/accept')->assertOk();
        $this->assertSame(['invitation.created', 'invitation.withdrawn', 'invitation.created', 'invitation.accepted'], AuditLog::query()->orderBy('id')->pluck('event')->all());
    }

    /** @return array<string, array{string}> */
    public static function auditedSteps(): array
    {
        return ['created' => ['created'], 'withdrawn' => ['withdrawn'], 'accepted' => ['accepted']];
    }

    #[DataProvider('auditedSteps')]
    public function test_nothing_changes_when_the_audit_row_cannot_be_written(string $step): void
    {
        $person = $this->person('invited');
        if ($step !== 'created') {
            $response = $this->invite(['email' => $person->email]);
        }
        if ($step === 'accepted') {
            $this->open($response->json('link'), $person);
        }
        $before = $this->databaseChecksum();
        AuditLog::creating(fn () => throw new RuntimeException('Audit is down.'));

        $response = match ($step) {
            'created' => $this->signIn($this->a['user'], $this->a['tenant']->id)->postJson('/merchant/invitations', ['email' => $person->email, 'role' => 'staff', 'scope_type' => 'tenant']),
            'withdrawn' => $this->deleteJson('/merchant/invitations/'.$response->json('id')),
            'accepted' => $this->postJson('/invitation/accept'),
        };

        $response->assertServerError();

        $this->assertSame($before, $this->databaseChecksum());
    }
}
