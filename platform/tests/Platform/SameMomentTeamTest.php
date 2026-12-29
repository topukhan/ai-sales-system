<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\TenantMembership;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;
use Tests\Support\RunsServer;

/** Somebody loses access at the moment something happens in a chat that is assigned to them. See HoldsLocks. */
class SameMomentTeamTest extends MessagingTestCase
{
    use HoldsLocks, RunsServer;

    private TenantMembership $leaving;

    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();

        ShopPolicy::query()->create(['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1, 'handoff_timeout_minutes' => 15]);
        $this->leaving = $this->member($this->a['tenant']->id, 'leaving', 'staff', 'shop', [$this->a['shop']->id]);
        $this->messenger(self::says('ann', 'mid.1', 'Hello'))->assertOk();
        $this->chat = Conversation::query()->sole();
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->patchJson($this->url('assign'), ['assigned_user_id' => $this->leaving->user_id])->assertOk();
    }

    /** @return array<string, array{string, bool, bool}> What happens in the chat, whether the person is moved or removed, and who is first. */
    public static function moments(): array
    {
        $cases = [];
        foreach (['an automatic reply', 'a message', 'the apology'] as $what) {
            foreach (['removed' => false, 'moved' => true] as $how => $isMoved) {
                $cases["{$what}, {$how} first"] = [$what, $isMoved, true];
                $cases["{$what}, {$how} second"] = [$what, $isMoved, false];
            }
        }

        return $cases;
    }

    #[DataProvider('moments')]
    public function test_both_finish_and_the_chat_belongs_to_nobody(string $what, bool $isMoved, bool $isTeamFirst): void
    {
        $starts = ['team' => $this->losesAccess($isMoved), 'chat' => $this->happensInTheChat($what)];

        $answers = $this->whileHolding('conversations', ['id' => $this->chat->id], $isTeamFirst ? $starts : array_reverse($starts));

        $this->assertSame($isMoved ? 200 : 204, $answers['team']['status'], $answers['team']['body']);
        $this->assertSame($what === 'a message' ? 200 : 0, $answers['chat']['status'], $answers['chat']['body']);
        $this->assertNull($this->chat->fresh()->assigned_user_id);
        $this->assertCount(1, $this->audit('conversation.unassigned'));
        $this->workerRuns();
        $this->assertSame(match ($what) {
            'the apology' => ['customer: Hello', 'assistant: '.self::REPLY, 'system: Sorry for the wait. Our team has your message and will reply as soon as possible.'],
            default => ['customer: Hello', 'assistant: '.self::REPLY, 'customer: One more', 'assistant: '.self::REPLY],
        }, $this->lines((int) $this->chat->id));
        $this->assertCount(2, $this->meta->texts());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /** @return array<string, array{bool}> */
    public static function whoComesFirst(): array
    {
        return ['the team change is first' => [true], 'the team change is second' => [false]];
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_person_without_access_cannot_write_to_the_customer_any_more(bool $isTeamFirst): void
    {
        $this->setChat('human', (int) $this->chat->id);
        $starts = ['team' => $this->losesAccess(false), 'reply' => fn (): RequestProcess => $this->act($this->leaving, 'POST', $this->url('replies'), ['body' => 'From me'])];

        $answers = $this->whileHolding('conversations', ['id' => $this->chat->id], $isTeamFirst ? $starts : array_reverse($starts));

        $this->assertSame([204, $isTeamFirst ? 403 : 201], [$answers['team']['status'], $answers['reply']['status']], (string) json_encode($answers));
        $this->assertNull($this->chat->fresh()->assigned_user_id);
        $this->assertSame($isTeamFirst ? 2 : 3, count($this->lines((int) $this->chat->id)));
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_chat_is_never_given_to_a_person_who_is_being_moved_away(bool $isTeamFirst): void
    {
        $assign = fn (): RequestProcess => $this->act($this->a['membership'], 'PATCH', $this->url('assign'), ['assigned_user_id' => $this->leaving->user_id]);
        $starts = ['team' => $this->losesAccess(true), 'assignment' => $assign];

        $answers = $this->whileHolding('conversations', ['id' => $this->chat->id], $isTeamFirst ? $starts : array_reverse($starts));

        $this->assertSame([200, $isTeamFirst ? 422 : 200], [$answers['team']['status'], $answers['assignment']['status']], (string) json_encode($answers));
        $this->assertNull($this->chat->fresh()->assigned_user_id);
    }

    /** An invitation only counts while the person who wrote it may invite. */
    #[DataProvider('whoComesFirst')]
    public function test_an_invitation_is_not_accepted_after_the_person_who_wrote_it_was_removed(bool $isTeamFirst): void
    {
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin');
        $guest = $this->person('guest');
        $link = $this->signIn($admin->user, $this->a['tenant']->id)
            ->postJson('/merchant/invitations', ['email' => $guest->email, 'role' => 'staff', 'scope_type' => 'tenant'])->assertCreated()->json('link');
        $starts = [
            'team' => fn (): RequestProcess => $this->act($this->a['membership'], 'DELETE', "/merchant/memberships/{$admin->id}"),
            'guest' => fn (): RequestProcess => new RequestProcess($guest, [['POST', '/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)]], ['POST', '/invitation/accept', []]]),
        ];

        $answers = $this->whileHolding('tenants', ['id' => $this->a['tenant']->id], $isTeamFirst ? $starts : array_reverse($starts));

        $this->assertSame([204, $isTeamFirst ? 422 : 200], [$answers['team']['status'], $answers['guest']['status']], (string) json_encode($answers));
        $this->assertSame(! $isTeamFirst, TenantMembership::query()->where('user_id', $guest->id)->exists());
    }

    private function losesAccess(bool $isMoved): Closure
    {
        if (! $isMoved) {
            return fn (): RequestProcess => $this->act($this->a['membership'], 'DELETE', "/merchant/memberships/{$this->leaving->id}");
        }
        $other = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Other', 'slug' => 'other-'.uniqid()]);

        return fn (): RequestProcess => $this->act($this->a['membership'], 'PATCH', "/merchant/memberships/{$this->leaving->id}", ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$other->id]]);
    }

    private function happensInTheChat(string $what): Closure
    {
        if ($what === 'the apology') {
            $this->setChat('human', (int) $this->chat->id);
            $this->minutesPass(20);

            return fn (): AppProcess => AppProcess::artisan(['messages:sweep'], self::SERVER);
        }
        $message = self::page($this->page, self::says('ann', 'mid.2', 'One more'));
        if ($what === 'a message') {
            return fn (): AppProcess => AppProcess::webhook($message, [...self::SERVER, 'QUEUE_CONNECTION' => 'sync']);
        }
        config()->set('queue.default', 'database');
        $this->webhook('messenger', $message)->assertOk();
        $this->oneJob()->answer();

        return $this->oneJob(...);
    }

    private function oneJob(): AppProcess
    {
        return AppProcess::artisan(['queue:work', '--once', '--sleep=0'], self::SERVER);
    }

    private function url(string $what): string
    {
        return "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chat->id}/{$what}";
    }

    /** @param  array<string, mixed>  $data */
    private function act(TenantMembership $actor, string $method, string $uri, array $data = []): RequestProcess
    {
        return new RequestProcess($actor->user, [['POST', '/merchant/tenant/switch', ['tenant_id' => $actor->tenant_id]], [$method, $uri, $data]]);
    }
}
