<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** A person leaves, or works in another shop from now on. Their chats need somebody else. */
class FreedChatsTest extends MessagingTestCase
{
    /** @return array<string, array{bool, string}> */
    public static function changes(): array
    {
        return ['the person is removed' => [false, 'member_removed'], 'the person is moved' => [true, 'access_changed']];
    }

    #[DataProvider('changes')]
    public function test_each_freed_chat_is_recorded_shown_and_given_only_to_somebody_who_can_open_the_shop(bool $isMoved, string $reason): void
    {
        $tenantId = (int) $this->a['tenant']->id;
        $shopId = (int) $this->a['shop']->id;
        $other = Shop::query()->create(['tenant_id' => $tenantId, 'name' => 'Other', 'slug' => 'other']);
        $leaving = $this->member($tenantId, 'leaving', 'staff', 'multi_shop', [$shopId, $other->id]);
        $elsewhere = $this->member($tenantId, 'elsewhere', 'staff', 'shop', [$other->id]);
        $colleague = $this->member($tenantId, 'colleague', 'staff', 'shop', [$shopId]);
        $this->messenger(self::says('ann', 'mid.1'), self::says('bob', 'mid.2'), self::says('cid', 'mid.3'))->assertOk();
        [$ann, $bob, $cid] = Conversation::query()->orderBy('id')->pluck('id')->all();
        foreach ([$ann, $bob] as $chat) {
            $this->assign($chat, $leaving)->assertOk();
        }
        $this->assign($cid, $colleague)->assertOk();
        $this->setChat('closed', $bob);
        $this->assertSame('leaving', $this->summaryOf($ann)['assigned_to']);

        $this->signIn($this->a['user'], $tenantId);
        $isMoved
            ? $this->patchJson("/merchant/memberships/{$leaving->id}", ['role' => 'staff', 'scope_type' => 'shop', 'shop_ids' => [$other->id]])->assertOk()
            : $this->deleteJson("/merchant/memberships/{$leaving->id}")->assertNoContent();

        $rows = AuditLog::query()->where('event', 'conversation.unassigned')->orderBy('subject_id')->get();
        $this->assertSame([[$ann, $shopId, 'conversation'], [$bob, $shopId, 'conversation']], $rows->map(static fn (AuditLog $row): array => [$row->subject_id, $row->shop_id, $row->subject_type])->all());
        foreach ($rows as $row) {
            $this->assertEquals(['user_id' => $leaving->user_id, 'reason' => $reason], $row->metadata);
            $this->assertSame([$this->a['user']->id, 'user'], [$row->actor_id, $row->actor_type]);
            $this->assertNotNull($row->created_at);
        }

        $unassigned = $this->getJson("/merchant/shops/{$shopId}/inbox/conversations?assigned_user_id=unassigned")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$ann, $bob], array_column($unassigned, 'id'));
        $this->assertNull($this->summaryOf($ann)['assigned_to']);

        $choices = array_column($this->chat($ann)['authorized_assignees'], 'user_id');
        $this->assertNotContains($leaving->user_id, $choices);
        $this->assertNotContains($elsewhere->user_id, $choices);
        $this->assign($ann, $leaving)->assertUnprocessable();
        $this->assign($ann, $elsewhere)->assertUnprocessable();
        $this->assertNull(Conversation::query()->findOrFail($ann)->assigned_user_id);
        $this->assign($ann, $colleague)->assertOk();
        $this->assertSame('colleague', $this->summaryOf($ann)['assigned_to']);
    }

    /** @return array<string, mixed> */
    private function summaryOf(int $chatId): array
    {
        return $this->chat($chatId)['conversation'];
    }

    private function assign(int $chatId, TenantMembership $to): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->patchJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chatId}/assign", ['assigned_user_id' => $to->user_id]);
    }
}
