<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Domain\Tenancy\Models\TenantMembership;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RequestProcess;

/**
 * Two people act at the same moment. Each request runs in its own process and database connection.
 *
 * This process first locks a row that both requests need. It lets go only when the server reports that both wait
 * for a lock, so both are inside the critical step. Nothing depends on how long anything takes.
 */
class SameMomentTest extends PlatformTestCase
{
    /** @var list<RequestProcess> */
    private array $processes = [];

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($this->processes as $process) {
            $process->stop();
        }

        parent::tearDown();
    }

    /** @return array<string, array{string, string, list<int>}> */
    public static function changesToTwoOwners(): array
    {
        return [
            'they demote each other' => ['PATCH', 'other', [200, 403]],
            'they remove each other' => ['DELETE', 'other', [204, 403]],
            'both demote themselves' => ['PATCH', 'self', [200, 422]],
            'both leave' => ['DELETE', 'self', [204, 422]],
        ];
    }

    /** @param  list<int>  $statuses */
    #[DataProvider('changesToTwoOwners')]
    public function test_two_owners_cannot_both_lose_their_role(string $method, string $target, array $statuses): void
    {
        $a = $this->seedTenantFixture('own');
        $first = $a['membership'];
        $second = $this->member($a['tenant']->id, 'second-owner', 'owner');
        $staff = ['role' => 'staff', 'scope_type' => 'tenant'];

        $answers = $this->whileHolding('tenants', ['id' => $a['tenant']->id], [
            fn () => $this->act($first, $method, '/merchant/memberships/'.($target === 'self' ? $first->id : $second->id), $staff),
            fn () => $this->act($second, $method, '/merchant/memberships/'.($target === 'self' ? $second->id : $first->id), $staff),
        ]);

        $this->assertStatuses($statuses, $answers);
        $this->assertSame(1, TenantMembership::query()->where('tenant_id', $a['tenant']->id)->where('role', 'owner')->count());
        $this->assertSame(1, AuditLog::query()->whereIn('event', ['membership.access_changed', 'membership.removed'])->count());
        $this->assertSame($target === 'self' ? 1 : 0, AuditLog::query()->where('event', 'membership.change_rejected')->count());
    }

    /** @return array<string, array{bool}> */
    public static function whoComesFirst(): array
    {
        return ['the removal is first' => [true], 'the assignment is first' => [false]];
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_chat_is_never_assigned_to_a_person_who_is_being_removed(bool $removalFirst): void
    {
        $a = $this->seedTenantFixture('rem');
        $leaving = $this->member($a['tenant']->id, 'leaving', 'staff');
        $admin = $this->member($a['tenant']->id, 'admin', 'admin');
        $assigned = Conversation::query()->create([
            ...$a['conversation']->only(['tenant_id', 'shop_id', 'channel_id', 'channel_identity_id']), 'assigned_user_id' => $leaving->user_id,
        ]);

        $requests = [
            'removal' => fn () => $this->act($a['membership'], 'DELETE', "/merchant/memberships/{$leaving->id}"),
            'assignment' => fn () => $this->act($admin, 'PATCH', "/merchant/shops/{$a['shop']->id}/inbox/conversations/{$a['conversation']->id}/assign", ['assigned_user_id' => $leaving->user_id]),
        ];
        // The member's own row, found by the index the foreign key uses: the removal deletes the row, and the
        // database checks it when a chat is assigned to that person.
        $answers = $this->whileHolding('tenant_memberships', $leaving->only(['tenant_id', 'user_id']), $removalFirst ? $requests : array_reverse($requests));

        $this->assertSame(204, $answers['removal']['status'], $answers['removal']['body']);
        $this->assertSame($removalFirst ? 422 : 200, $answers['assignment']['status'], $answers['assignment']['body']);
        $this->assertFalse(TenantMembership::query()->whereKey($leaving->id)->exists());
        $this->assertNull($a['conversation']->fresh()->assigned_user_id);
        $this->assertNull($assigned->fresh()->assigned_user_id);
        $this->assertSame($removalFirst ? 1 : 0, AuditLog::query()->where('event', 'conversation.transition_rejected')->count());
    }

    public function test_two_accepts_of_one_invitation_create_one_membership(): void
    {
        $a = $this->seedTenantFixture('acc');
        $person = $this->person('invited');
        $link = $this->signIn($a['user'], $a['tenant']->id)
            ->postJson('/merchant/invitations', ['email' => $person->email, 'role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$a['shop']->id]])
            ->assertCreated()->json('link');
        $accept = fn () => new RequestProcess($person, [
            ['POST', '/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)]],
            ['POST', '/invitation/accept', []],
        ]);

        $answers = $this->whileHolding('tenants', ['id' => $a['tenant']->id], [$accept, $accept]);

        $this->assertStatuses([200, 422], $answers);
        $this->assertSame(1, TenantMembership::query()->where('user_id', $person->id)->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'invitation.accepted')->count());
    }

    public function test_two_invitations_to_one_email_leave_one_that_works(): void
    {
        $a = $this->seedTenantFixture('inv');
        $admin = $this->member($a['tenant']->id, 'admin', 'admin');
        $data = ['email' => 'invited@example.test', 'role' => 'staff', 'scope_type' => 'tenant'];

        $answers = $this->whileHolding('tenants', ['id' => $a['tenant']->id], [
            fn () => $this->act($a['membership'], 'POST', '/merchant/invitations', $data),
            fn () => $this->act($admin, 'POST', '/merchant/invitations', $data),
        ]);

        $this->assertStatuses([201, 201], $answers);
        $hashes = array_map(fn (array $answer): string => hash('sha256', (string) parse_url(json_decode($answer['body'], true)['link'], PHP_URL_FRAGMENT)), $answers);
        $this->assertSame(1, TenantInvitation::query()->count());
        $this->assertContains(TenantInvitation::query()->value('token_hash'), $hashes);
    }

    public function test_a_double_submit_creates_one_business(): void
    {
        $person = $this->person('founder');
        $create = fn () => new RequestProcess($person, [
            ['POST', '/merchant/tenants', ['name' => 'Business', 'shop_name' => 'Shop', 'submission_key' => '5b0c1c3e-9d1f-4d0e-8a53-0f6f3f1f7a10']],
        ]);

        // Saving the business checks that its founder exists, which waits for this row.
        $answers = $this->whileHolding('users', ['id' => $person->id], [$create, $create]);

        $this->assertStatuses([200, 201], $answers);
        $this->assertSame(json_decode($answers[0]['body'], true), json_decode($answers[1]['body'], true));
        $this->assertSame([1, 1, 1], [Tenant::query()->count(), Shop::query()->count(), TenantMembership::query()->count()]);
        $this->assertSame(1, AuditLog::query()->where('event', 'tenant.created')->count());
    }

    public function test_the_first_two_changes_of_a_policy_are_both_kept(): void
    {
        $a = $this->seedTenantFixture('pol');
        $url = "/merchant/shops/{$a['shop']->id}/policy";

        $answers = $this->whileHolding('shops', ['id' => $a['shop']->id], [
            fn () => $this->act($a['membership'], 'PUT', $url, ['cod_fee' => '20']),
            fn () => $this->act($a['membership'], 'PUT', $url, ['refund_policy_text' => '7 days']),
        ]);

        $this->assertStatuses([200, 200], $answers);
        $policy = ShopPolicy::query()->sole();
        $this->assertSame(['20.00', '7 days', 2], [$policy->cod_fee, $policy->refund_policy_text, $policy->policy_version]);
    }

    public function test_two_ai_keys_saved_together_leave_one(): void
    {
        $a = $this->seedTenantFixture('key');
        $save = fn (string $key) => fn () => $this->act($a['membership'], 'PUT', "/merchant/shops/{$a['shop']->id}/secrets", ['provider' => 'gemini', 'api_key' => $key]);

        $answers = $this->whileHolding('shops', ['id' => $a['shop']->id], [$save('fake-ai-key-0000000001'), $save('fake-ai-key-0000000002')]);

        $this->assertStatuses([200, 200], $answers);
        $this->assertSame('fake-ai-key-0000000002', AiProviderConfig::query()->sole()->encrypted_api_key);
    }

    /** The rights are read again once the request holds the business, after the removal that came first. */
    public function test_an_admin_who_is_being_removed_cannot_change_the_setup_anymore(): void
    {
        $a = $this->seedTenantFixture('adm');
        $admin = $this->member($a['tenant']->id, 'admin', 'admin');

        $answers = $this->whileHolding('tenants', ['id' => $a['tenant']->id], [
            fn () => $this->act($a['membership'], 'DELETE', "/merchant/memberships/{$admin->id}"),
            fn () => $this->act($admin, 'PUT', "/merchant/shops/{$a['shop']->id}/policy", ['cod_fee' => '20']),
        ]);

        $this->assertSame([204, 403], array_column($answers, 'status'), json_encode($answers, JSON_THROW_ON_ERROR));
        $this->assertSame(0, ShopPolicy::query()->count());
    }

    /** @param  array<string, mixed>  $data */
    private function act(TenantMembership $actor, string $method, string $uri, array $data = []): RequestProcess
    {
        return new RequestProcess($actor->user, [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $actor->tenant_id]],
            [$method, $uri, $data],
        ]);
    }

    /**
     * Starts the requests in the given order while the row is locked. The next one starts when the one before it waits.
     *
     * @param  array<string, int>  $row
     * @param  array<array-key, Closure(): RequestProcess>  $requests
     * @return array<array-key, array{status: int, body: string}>
     */
    private function whileHolding(string $table, array $row, array $requests): array
    {
        DB::beginTransaction();
        DB::table($table)->where($row)->lockForUpdate()->sole();

        $started = [];
        foreach ($requests as $name => $request) {
            $this->processes[] = $started[$name] = $request();
            $this->waitUntilBlocked(count($started), $started[$name]);
        }

        DB::commit();

        return array_map(fn (RequestProcess $process): array => $process->answer(), $started);
    }

    private function waitUntilBlocked(int $count, RequestProcess $latest): void
    {
        $deadline = microtime(true) + 20;
        do {
            $blocked = $this->blockedConnections();
            if ($blocked === $count) {
                return;
            }
            if (! $latest->isRunning()) {
                $this->fail('The request finished without waiting for the lock: '.json_encode($latest->answer()));
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->fail("Expected {$count} requests to wait for a lock, saw {$blocked}.");
    }

    /**
     * How many connections to this database wait for a row lock right now, from a live source on each server.
     * information_schema.INNODB_TRX has both, but as a cache that test runs side by side keep from refreshing.
     */
    private function blockedConnections(): int
    {
        if (! str_contains((string) DB::selectOne('SELECT VERSION() AS v')->v, 'MariaDB')) {
            return (int) DB::selectOne(
                "SELECT COUNT(DISTINCT l.THREAD_ID) AS n FROM performance_schema.data_locks l
                 JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE l.LOCK_STATUS = 'WAITING' AND t.PROCESSLIST_DB = DATABASE()",
            )->n;
        }

        $waiting = [];
        foreach (explode('---TRANSACTION ', (string) DB::selectOne('SHOW ENGINE INNODB STATUS')->Status) as $transaction) {
            if (preg_match('/^LOCK WAIT .*^MariaDB thread id (\d+)/ms', $transaction, $match) === 1) {
                $waiting[] = (int) $match[1];
            }
        }

        return DB::table('information_schema.PROCESSLIST')->where('DB', DB::getDatabaseName())->whereIn('ID', $waiting)->count();
    }

    /**
     * @param  list<int>  $expected
     * @param  array<array-key, array{status: int, body: string}>  $answers
     */
    private function assertStatuses(array $expected, array $answers): void
    {
        $this->assertEqualsCanonicalizing($expected, array_column($answers, 'status'), json_encode($answers, JSON_THROW_ON_ERROR));
    }
}
