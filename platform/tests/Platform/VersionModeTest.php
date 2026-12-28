<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class VersionModeTest extends PlatformTestCase
{
    public function test_v1_addresses_do_not_exist_in_v2_mode(): void
    {
        $user = User::factory()->create();

        foreach (['/products', '/widgets', '/inbox/conversations', '/inbox/orders', '/messenger/pages', '/ai/key', '/pricing'] as $uri) {
            $this->actingAs($user)->getJson($uri)->assertNotFound();
        }
        $this->getJson('/api/widget/any/bootstrap')->assertNotFound();
        $this->postJson('/api/messenger/webhook')->assertNotFound();
    }

    public function test_v2_registration_creates_only_the_person_and_signs_them_in(): void
    {
        $this->get('/register')->assertOk()->assertSee('data-page="register"', false)->assertSee('accountOnly', false);
        $this->get('/')->assertRedirect('/login');

        $this->post('/register', $this->registration('New@Example.test'))->assertRedirect('/');

        $user = User::query()->sole();
        $this->assertSame('new@example.test', $user->email);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->get('/')->assertOk()->assertSee('new@example.test');
    }

    public function test_v2_registration_does_not_reveal_a_registered_email_and_changes_nothing(): void
    {
        $user = User::factory()->create(['email' => 'taken@example.test', 'name' => 'Original']);

        $reply = $this->postJson('/register', $this->registration('Taken@example.test'))->assertOk()->assertJsonPath('redirect', '/login');
        $this->assertStringNotContainsStringIgnoringCase('taken', (string) $reply->getContent());
        $this->assertStringNotContainsStringIgnoringCase('exists', (string) $reply->getContent());
        $this->post('/register', $this->registration('taken@example.test'))->assertRedirect('/login')->assertSessionHasNoErrors();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertSame('Original', $user->fresh()->name);
        $this->assertSame($user->password, $user->fresh()->password);
    }

    public function test_v2_registration_is_throttled(): void
    {
        config(['rate_limits.auth_register' => 1]);

        $this->post('/register', $this->registration('first@example.test'))->assertRedirect('/');
        Auth::logout();
        $this->post('/register', $this->registration('second@example.test'))->assertTooManyRequests();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_login_and_logout_work_without_any_v1_table(): void
    {
        $user = User::factory()->create(['email' => 'person@example.test', 'password' => 'secret1234']);

        $this->post('/login', ['email' => 'person@example.test', 'password' => 'secret1234'])
            ->assertRedirect('/')->assertSessionMissing('current_merchant_id');
        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    /** @return array<string, string> */
    private function registration(string $email): array
    {
        return ['name' => 'Person', 'email' => $email, 'password' => 'secret1234', 'password_confirmation' => 'secret1234'];
    }
}
