<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Str;

class MinimalInboxTest extends PlatformTestCase
{
    public function test_d3_scoped_list_pagination_basic_filters_history_and_minimal_ui(): void
    {
        $a = $this->seedTenantFixture('inba');
        $b = $this->seedTenantFixture('inbb');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'inb-shop-2']);

        // Extra Shop 1 conversations: one unanswered HUMAN handoff, one CLOSED.
        $humanConv = Conversation::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $a['channel']->id,
            'channel_identity_id' => $a['identity']->id, 'customer_id' => $a['customer']->id,
            'handling_mode' => 'human', 'conversation_mode' => 'handoff', 'inbox_status' => 'waiting_merchant',
            'last_customer_message_at' => now(),
        ]);
        HandoffEpisode::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $humanConv->id,
            'episode_id' => (string) Str::uuid(), 'reason' => 'unknown_question', 'triggered_by' => 'ai',
            'started_at' => now()->subMinutes(5), 'timeout_at' => now()->addMinutes(10),
        ]);
        $closedConv = Conversation::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $a['channel']->id,
            'channel_identity_id' => $a['identity']->id, 'customer_id' => $a['customer']->id,
            'handling_mode' => 'ai', 'conversation_mode' => 'browsing', 'inbox_status' => 'closed',
            'last_customer_message_at' => now()->subMinutes(20),
        ]);

        // Seed 3 messages for history pagination check.
        $m1 = $this->makeMsg($a, $humanConv, 'customer', 'First');
        $m2 = $this->makeMsg($a, $humanConv, 'customer', 'Second');
        $m3 = $this->makeMsg($a, $humanConv, 'customer', 'Third');

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);

        // Minimal UI page renders cleanly with shop props (no secrets).
        $this->get("/merchant/shops/{$a['shop']->id}/inbox")
            ->assertOk()
            ->assertSee('data-page="merchant-inbox"', false)
            ->assertSee($a['shop']->name);

        // Tenant/shop-scoped paginated list: 3 rows in Shop 1, 0 from Tenant B, unanswered_handoff_count = 1.
        $p1 = $this->getJson("/merchant/shops/{$a['shop']->id}/inbox/conversations?per_page=2&page=1")
            ->assertOk()
            ->assertJsonPath('unanswered_handoff_count', 1)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data');

        $returnedIds = collect($p1->json('data'))->pluck('id')->all();
        $this->assertNotContains($b['conversation']->id, $returnedIds);

        // Basic status filters: human, closed, open.
        $this->getJson("/merchant/shops/{$a['shop']->id}/inbox/conversations?status=human")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $humanConv->id)
            ->assertJsonPath('data.0.takeover_status', 'unassigned_waiting')
            ->assertJsonPath('data.0.timeout_apology_status', 'pending');

        $this->getJson("/merchant/shops/{$a['shop']->id}/inbox/conversations?status=closed")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $closedConv->id);

        // Detail + cursor-paginated message history.
        $d1 = $this->getJson("/merchant/shops/{$a['shop']->id}/inbox/conversations/{$humanConv->id}?limit=2")
            ->assertOk()
            ->assertJsonPath('history_meta.has_more', true)
            ->assertJsonPath('messages.0.id', $m2->id)
            ->assertJsonPath('messages.1.id', $m3->id);

        $beforeId = (int) $d1->json('history_meta.next_before_id');
        $this->getJson("/merchant/shops/{$a['shop']->id}/inbox/conversations/{$humanConv->id}?limit=2&before_id={$beforeId}")
            ->assertOk()
            ->assertJsonPath('history_meta.has_more', false)
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $m1->id);

        // Shop 2 is empty for Shop 1's conversations.
        $this->getJson("/merchant/shops/{$shop2->id}/inbox/conversations")
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('unanswered_handoff_count', 0);
    }

    public function test_assignment_allows_only_authorized_shop_members_and_rejects_cross_tenant_or_other_shop_staff(): void
    {
        $a = $this->seedTenantFixture('asga');
        $b = $this->seedTenantFixture('asgb');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'asg-shop-2']);

        $staff1 = $this->makeScopedStaff($a['tenant']->id, $a['shop']->id, 'staff1@example.test');
        $staff2 = $this->makeScopedStaff($a['tenant']->id, $shop2->id, 'staff2@example.test');

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);
        $url = "/merchant/shops/{$a['shop']->id}/inbox/conversations/{$a['conversation']->id}/assign";

        // Authorized Shop 1 staff succeeds.
        $this->patchJson($url, ['assigned_user_id' => $staff1->id])
            ->assertOk()
            ->assertJsonPath('assigned_user_id', $staff1->id);
        $this->assertSame($staff1->id, (int) $a['conversation']->fresh()->assigned_user_id);

        // Same-tenant Staff assigned ONLY to Shop 2 rejected 422 (no unauthorized assign).
        $this->patchJson($url, ['assigned_user_id' => $staff2->id])->assertUnprocessable();
        $this->assertSame($staff1->id, (int) $a['conversation']->fresh()->assigned_user_id);

        // Cross-tenant Owner B rejected 422.
        $this->patchJson($url, ['assigned_user_id' => $b['user']->id])->assertUnprocessable();
        $this->assertSame($staff1->id, (int) $a['conversation']->fresh()->assigned_user_id);

        // Unassign works cleanly.
        $this->patchJson($url, ['assigned_user_id' => null])->assertOk()->assertJsonPath('assigned_user_id', null);
    }

    public function test_status_transitions_human_closed_restrictions_manual_reply_and_24h_window_guard(): void
    {
        $a = $this->seedTenantFixture('tr');
        ShopPolicy::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'policy_version' => 1, 'handoff_timeout_minutes' => 15,
        ]);
        $a['conversation']->update(['last_customer_message_at' => now()->subMinutes(10)]);

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);
        $base = "/merchant/shops/{$a['shop']->id}/inbox/conversations/{$a['conversation']->id}";

        // Manual reply while still in AI mode is blocked (422) -> must take over to HUMAN first.
        $this->postJson("{$base}/replies", ['body' => 'Premature reply'])->assertUnprocessable();
        $this->assertSame(0, Message::query()->where('conversation_id', $a['conversation']->id)->count());

        // Switch OPEN/AI -> HUMAN creates active HandoffEpisode with timeout_at.
        $this->patchJson("{$base}/status", ['status' => 'human'])
            ->assertOk()
            ->assertJsonPath('handling_mode', 'human')
            ->assertJsonPath('inbox_status', 'waiting_merchant');

        $episode = HandoffEpisode::query()->where('conversation_id', $a['conversation']->id)->firstOrFail();
        $this->assertNull($episode->first_human_reply_at);
        $this->assertNotNull($episode->timeout_at);

        // Safe manual reply in HUMAN mode succeeds, sets first_human_reply_at, and dedups by client_message_id.
        $r1 = $this->postJson("{$base}/replies", ['body' => 'We will check now.', 'client_message_id' => 'cm-1'])
            ->assertCreated()
            ->assertJsonPath('role', 'merchant')
            ->assertJsonPath('delivery.state', 'pending');
        $r2 = $this->postJson("{$base}/replies", ['body' => 'We will check now.', 'client_message_id' => 'cm-1'])
            ->assertCreated();
        $this->assertSame($r1->json('id'), $r2->json('id'));
        $this->assertSame(1, Message::query()->where('conversation_id', $a['conversation']->id)->count());
        $this->assertNotNull($episode->fresh()->first_human_reply_at);
        $this->assertSame('waiting_customer', $a['conversation']->fresh()->inbox_status);

        // More than 24 hours after the customer wrote, nothing may be sent, and everybody can see that.
        $a['conversation']->update(['last_customer_message_at' => now()->subHours(26)]);
        $this->postJson("{$base}/replies", ['body' => 'Late follow-up', 'client_message_id' => 'cm-2'])
            ->assertCreated()
            ->assertJsonPath('delivery', ['state' => 'skipped', 'label' => 'Not sent: the customer last wrote more than 24 hours ago']);
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'message.skipped')->exists());

        // Close conversation -> resolves episode; reply & direct HUMAN toggle rejected 422.
        $this->patchJson("{$base}/status", ['status' => 'closed'])
            ->assertOk()
            ->assertJsonPath('inbox_status', 'closed');
        $this->assertNotNull($episode->fresh()->resolved_at);

        $this->postJson("{$base}/replies", ['body' => 'After close'])->assertUnprocessable();
        $this->patchJson("{$base}/status", ['status' => 'human'])->assertUnprocessable();
        $this->patchJson("{$base}/status", ['status' => 'closed'])->assertUnprocessable();

        // Authorized reopen CLOSED -> OPEN/AI works.
        $this->patchJson("{$base}/status", ['status' => 'open'])
            ->assertOk()
            ->assertJsonPath('inbox_status', 'open')
            ->assertJsonPath('handling_mode', 'ai');
    }

    public function test_role_x_shop_and_cross_tenant_isolation_on_every_inbox_endpoint(): void
    {
        $a = $this->seedTenantFixture('iso1');
        $b = $this->seedTenantFixture('iso2');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'iso-shop-2']);
        $staff1 = $this->makeScopedStaff($a['tenant']->id, $a['shop']->id, 'staff-iso1@example.test');

        // Unauthenticated denied 401.
        $this->getJson("/merchant/shops/{$a['shop']->id}/inbox/conversations")->assertUnauthorized();

        // Tenant B cannot see or mutate Tenant A inbox (404 across every endpoint).
        $this->actingAs($b['user'])->withSession(['active_tenant_id' => $b['tenant']->id]);
        $baseA = "/merchant/shops/{$a['shop']->id}/inbox/conversations";
        $this->get("/merchant/shops/{$a['shop']->id}/inbox")->assertNotFound();
        $this->getJson($baseA)->assertNotFound();
        $this->getJson("{$baseA}/{$a['conversation']->id}")->assertNotFound();
        $this->patchJson("{$baseA}/{$a['conversation']->id}/assign", ['assigned_user_id' => $b['user']->id])->assertNotFound();
        $this->patchJson("{$baseA}/{$a['conversation']->id}/status", ['status' => 'human'])->assertNotFound();
        $this->postJson("{$baseA}/{$a['conversation']->id}/replies", ['body' => 'Hijack'])->assertNotFound();

        // Staff(shop=shop1) can operate in Shop 1, denied 404 in Shop 2 (CH-09).
        $this->actingAs($staff1)->withSession(['active_tenant_id' => $a['tenant']->id]);
        $this->getJson($baseA)->assertOk();
        $this->patchJson("{$baseA}/{$a['conversation']->id}/status", ['status' => 'human'])->assertOk();
        $this->postJson("{$baseA}/{$a['conversation']->id}/replies", ['body' => 'Staff reply'])->assertCreated();

        $this->get("/merchant/shops/{$shop2->id}/inbox")->assertNotFound();
        $this->getJson("/merchant/shops/{$shop2->id}/inbox/conversations")->assertNotFound();
        $this->getJson("{$baseA}/{$b['conversation']->id}")->assertNotFound();
    }

    /** @param array<string, mixed> $fixture */
    private function makeMsg(array $fixture, Conversation $conversation, string $role, string $body): Message
    {
        return Message::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'shop_id' => $fixture['shop']->id,
            'conversation_id' => $conversation->id, 'channel_id' => $fixture['channel']->id,
            'role' => $role, 'body' => $body,
        ]);
    }

    private function makeScopedStaff(int $tenantId, int $shopId, string $email): User
    {
        $user = User::query()->create(['name' => 'Staff', 'email' => $email, 'password' => 'secret1234']);
        $mem = TenantMembership::query()->create([
            'tenant_id' => $tenantId, 'user_id' => $user->id, 'role' => 'staff', 'scope_type' => 'shop',
        ]);
        MembershipShopScope::query()->create([
            'tenant_id' => $tenantId, 'membership_id' => $mem->id, 'shop_id' => $shopId,
        ]);

        return $user;
    }
}
