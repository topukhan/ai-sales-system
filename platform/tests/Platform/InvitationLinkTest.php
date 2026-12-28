<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Tenancy\Mail\TeamInvitationMail;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Where the link goes, what it reveals, and how a visitor gets from the link to accepting. */
class InvitationLinkTest extends InvitationTestCase
{
    public function test_the_token_is_shown_once_and_stored_only_as_a_hash(): void
    {
        $response = $this->invite(['email' => 'invited@example.test'])->assertHeader('Cache-Control', 'no-store, private');
        $token = (string) parse_url($response->json('link'), PHP_URL_FRAGMENT);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertStringStartsWith(config('app.url').'/invitation#', $response->json('link'));
        $this->assertSame(hash('sha256', $token), TenantInvitation::query()->sole()->token_hash);

        foreach ([$this->getJson('/merchant/invitations'), $this->getJson('/merchant/audit-logs')] as $later) {
            $this->assertStringNotContainsString($token, (string) $later->assertOk()->getContent());
            $this->assertStringNotContainsString(hash('sha256', $token), (string) $later->getContent());
        }
        foreach (DB::select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $table) {
            $this->assertStringNotContainsString($token, (string) json_encode(DB::table($table->name)->get()), "Token found in {$table->name}.");
        }
    }

    public function test_the_link_is_emailed_at_once_and_never_through_the_queue(): void
    {
        Mail::fake();
        $link = $this->invite(['email' => 'invited@example.test'])->json('link');

        Mail::assertSent(TeamInvitationMail::class, function (TeamInvitationMail $mail) use ($link): bool {
            $mail->assertSeeInText($link);
            $mail->assertSeeInText($this->a['tenant']->name);

            return $mail->hasTo('invited@example.test');
        });
        $this->assertNotInstanceOf(ShouldQueue::class, new TeamInvitationMail('x', 'y', now()));
        Mail::assertNothingQueued();
    }

    public function test_a_mail_failure_keeps_the_invitation_and_logs_no_link(): void
    {
        $person = $this->person('invited');
        $log = Log::spy();
        Mail::shouldReceive('to->send')->once()->andThrow(new RuntimeException('Could not send: /invitation#secret'));

        $link = $this->invite(['email' => $person->email])->assertJsonPath('email_sent', false)->json('link');

        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === [
            'invitation_id' => TenantInvitation::query()->sole()->id, 'error' => RuntimeException::class,
        ]);
        $this->open($link, $person)->postJson('/invitation/accept')->assertOk();
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function mailersThatWriteToTheLog(): array
    {
        return [
            'log' => ['log', []],
            'smtp, then log' => ['failover', ['transport' => 'failover', 'mailers' => ['array', 'log']]],
        ];
    }

    /** @param  array<string, mixed>  $config */
    #[DataProvider('mailersThatWriteToTheLog')]
    public function test_the_link_is_not_mailed_when_mail_ends_in_the_log_file(string $mailer, array $config): void
    {
        config(['mail.default' => $mailer, 'mail.mailers.failover' => $config]);
        Mail::fake();

        $this->invite(['email' => 'invited@example.test'])->assertJsonPath('email_sent', false);

        Mail::assertNothingSent();
    }

    public function test_a_signed_out_person_can_register_and_then_accept(): void
    {
        $link = $this->invite(['email' => 'new@example.test'])->json('link');
        $this->signOut();

        $this->get('/invitation')->assertOk()->assertDontSee('Create an account');
        $this->post('/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)])->assertRedirect('/invitation');
        $this->get('/invitation')->assertOk()->assertSee('Log in')->assertSee('Create an account')->assertDontSee($this->a['tenant']->name);
        $this->postJson('/invitation/accept')->assertUnauthorized();

        $account = ['name' => 'New', 'email' => 'New@example.test', 'password' => 'secret1234', 'password_confirmation' => 'secret1234'];
        $this->post('/register', $account)->assertRedirect('/');
        $this->get('/')->assertRedirect('/invitation');
        $this->get('/invitation')->assertOk()->assertSee('new@example.test')->assertSee('Accept invitation');
        $this->post('/invitation/accept')->assertRedirect('/');

        $this->get('/')->assertOk();
        $this->assertSame('staff', TenantMembership::query()->where('user_id', User::query()->where('email', 'new@example.test')->sole()->id)->sole()->role);
    }

    public function test_a_signed_out_person_can_log_in_and_then_accept_or_leave_it(): void
    {
        $person = $this->person('invited');
        $link = $this->invite(['email' => $person->email])->json('link');
        $this->signOut();

        $this->post('/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)]);
        $this->post('/login', ['email' => $person->email, 'password' => 'secret1234'])->assertRedirect('/');
        $this->get('/')->assertRedirect('/invitation');

        $this->post('/invitation')->assertRedirect('/'); // "Not now"
        $this->get('/')->assertOk();
        $this->post('/invitation/accept')->assertUnprocessable()->assertSee(self::UNUSABLE);

        $this->post('/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)]);
        $this->post('/invitation/accept')->assertRedirect('/');
        $this->assertTrue(TenantMembership::query()->where('user_id', $person->id)->exists());
    }

    public function test_opening_a_link_says_nothing_about_the_token_and_keeps_it_out_of_the_session(): void
    {
        $real = (string) parse_url($this->invite(['email' => 'invited@example.test'])->json('link'), PHP_URL_FRAGMENT);
        $pages = [];
        foreach ([$real, str_repeat('0', 64)] as $token) {
            $this->signOut();
            $this->post('/invitation', ['token' => $token])->assertRedirect('/invitation');
            $this->assertStringNotContainsString($token, (string) json_encode(session()->all()));
            $pages[] = preg_replace('/name="_token" value="[^"]*"/', '', (string) $this->get('/invitation')->assertOk()->getContent());
        }

        $this->assertSame($pages[0], $pages[1]);
        $this->assertStringNotContainsString($real, $pages[0]);
    }

    public function test_creating_opening_and_accepting_are_rate_limited(): void
    {
        config(['rate_limits.invitation_create' => 2, 'rate_limits.invitation_accept' => 2]);
        $this->invite(['email' => 'one@example.test']);
        $this->invite(['email' => 'two@example.test']);
        $this->postJson('/merchant/invitations', ['email' => 'three@example.test', 'role' => 'staff', 'scope_type' => 'tenant'])->assertTooManyRequests();
        $this->assertSame(2, TenantInvitation::query()->count());

        $this->post('/invitation', ['token' => 'x'])->assertRedirect();
        $this->postJson('/invitation/accept')->assertUnprocessable();
        $this->postJson('/invitation/accept')->assertTooManyRequests();
        $this->post('/invitation', ['token' => 'x'])->assertTooManyRequests();
    }
}
