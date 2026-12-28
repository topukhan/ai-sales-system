<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Models\User;
use Illuminate\Testing\TestResponse;

/** One business ($this->a) with an owner who invites people. */
abstract class InvitationTestCase extends PlatformTestCase
{
    protected const UNUSABLE = 'This invitation cannot be used with this account. Ask the person who invited you for a new one.';

    /** @var array<string, mixed> */
    protected array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->a = $this->seedTenantFixture('inv');
    }

    /** @param  array<string, mixed>  $data */
    protected function invite(array $data, ?User $inviter = null): TestResponse
    {
        return $this->signIn($inviter ?? $this->a['user'], $this->a['tenant']->id)
            ->postJson('/merchant/invitations', $data + ['role' => 'staff', 'scope_type' => 'tenant'])->assertCreated();
    }

    protected function open(?string $link, User $visitor): static
    {
        $this->signIn($visitor);
        if ($link !== null) {
            $this->post('/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)])->assertRedirect('/invitation');
        }

        return $this;
    }

    protected function signOut(): void
    {
        $this->flushSession();
        $this->app->make('auth')->forgetGuards();
    }
}
