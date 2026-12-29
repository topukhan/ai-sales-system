<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\OrdersByAPerson;

/** A refused change to a chat or an order: 422, nothing changed, and one audit row that says who tried what. */
class RejectedChangeAuditTest extends PlatformTestCase
{
    use OrdersByAPerson;

    /** @return array<string, array{array<string, mixed>, string, string, array<string, mixed>, string}> */
    public static function refusedChatChanges(): array
    {
        $closed = ['inbox_status' => 'closed'];

        return [
            'close a closed chat' => [$closed, 'PATCH', 'status', ['status' => 'closed'], 'already_closed'],
            'take over a closed chat' => [$closed, 'PATCH', 'status', ['status' => 'human'], 'human_on_closed'],
            'reply to a closed chat' => [$closed, 'POST', 'replies', ['body' => 'Hi'], 'reply_on_closed'],
            'reply while the AI answers' => [['handling_mode' => 'ai'], 'POST', 'replies', ['body' => 'Hi'], 'reply_requires_human_mode'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('refusedChatChanges')]
    public function test_a_refused_chat_change_is_recorded_once(array $state, string $method, string $action, array $data, string $reason): void
    {
        $a = $this->seedTenantFixture('chat');
        $a['conversation']->update($state);

        $this->assertRefusedAndRecorded($a, $method, "inbox/conversations/{$a['conversation']->id}/{$action}", $data, 'conversation', $a['conversation']->id, ['reason' => $reason]);
    }

    public function test_a_refused_assignment_is_recorded_once_with_the_person_it_named(): void
    {
        $a = $this->seedTenantFixture('asg');
        $other = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Other', 'slug' => 'other']);
        $outside = $this->member($a['tenant']->id, 'outside', 'staff', 'shop', [$other->id]);
        $stranger = $this->person('stranger');
        $a['conversation']->update(['assigned_user_id' => $a['user']->id]);

        foreach ([$outside->user_id, $stranger->id, 999999] as $target) {
            $this->assertRefusedAndRecorded($a, 'PATCH', "inbox/conversations/{$a['conversation']->id}/assign", ['assigned_user_id' => $target],
                'conversation', $a['conversation']->id, ['reason' => 'unauthorized_assignee', 'target_user_id' => $target]);
            AuditLog::query()->delete();
        }
    }

    /** @return array<string, array{array<string, mixed>, string, array<string, mixed>, string}> */
    public static function refusedOrderChanges(): array
    {
        $cancelled = ['status' => 'cancelled'];

        return [
            'confirm a confirmed order' => [['status' => 'confirmed'], 'confirm', [], 'invalid_confirm_state'],
            'confirm before the payment is checked' => [['payment_status' => 'proof_submitted'], 'confirm', [], 'payment_not_verified'],
            'cancel a cancelled order' => [$cancelled, 'cancel', ['cancellation_reason' => 'Again'], 'already_cancelled'],
            'pay for a cancelled order' => [$cancelled, 'payments', ['method' => 'bkash'], 'payment_proof_on_cancelled'],
            'pay for a paid order' => [['payment_status' => 'verified'], 'payments', ['method' => 'bkash'], 'payment_already_verified'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('refusedOrderChanges')]
    public function test_a_refused_order_change_is_recorded_once(array $state, string $action, array $data, string $reason): void
    {
        $a = $this->seedTenantFixture('ord');
        if (($state['status'] ?? null) === 'confirmed') {
            $this->withCustomerYes($a['order'], $a['user']->id);
        }
        $a['order']->update($state);

        $this->assertRefusedAndRecorded($a, 'POST', "orders/{$a['order']->id}/{$action}", $data, 'order', $a['order']->id, ['reason' => $reason]);
    }

    public function test_a_refused_payment_check_is_recorded_once(): void
    {
        $a = $this->seedTenantFixture('pay');
        $submission = OrderPaymentSubmission::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'order_id' => $a['order']->id, 'method' => 'bkash', 'status' => 'rejected',
        ]);

        $this->assertRefusedAndRecorded($a, 'POST', "orders/{$a['order']->id}/payments/{$submission->id}/verify", [], 'order', $a['order']->id,
            ['reason' => 'invalid_payment_verification_state', 'submission_id' => $submission->id]);
    }

    public function test_the_person_still_gets_the_reason_when_the_audit_row_cannot_be_written(): void
    {
        $a = $this->seedTenantFixture('down');
        $a['order']->update(['status' => 'cancelled']);
        AuditLog::creating(fn () => throw new RuntimeException('Audit is down.'));

        $this->signIn($a['user'], $a['tenant']->id)
            ->postJson("/merchant/shops/{$a['shop']->id}/orders/{$a['order']->id}/cancel", ['cancellation_reason' => 'Again'])
            ->assertUnprocessable()->assertExactJson(['error' => 'Order is already cancelled.']);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function assertRefusedAndRecorded(array $a, string $method, string $path, array $data, string $subjectType, int $subjectId, array $metadata): void
    {
        $before = $this->rowsExceptAudit();

        $this->signIn($a['user'], $a['tenant']->id)->json($method, "/merchant/shops/{$a['shop']->id}/{$path}", $data)
            ->assertUnprocessable()->assertJsonStructure(['error']);

        $this->assertSame($before, $this->rowsExceptAudit());
        $row = AuditLog::query()->sole();
        $this->assertSame(
            ["{$subjectType}.transition_rejected", $a['shop']->id, 'user', $a['user']->id, $subjectType, $subjectId],
            [$row->event, $row->shop_id, $row->actor_type, $row->actor_id, $row->subject_type, $row->subject_id],
        );
        $this->assertEquals($metadata, $row->metadata);
    }

    private function rowsExceptAudit(): string
    {
        return (string) json_encode(array_map(fn (string $table): mixed => DB::table($table)->get(), [
            'conversations' => 'conversations', 'messages' => 'messages', 'handoff_episodes' => 'handoff_episodes',
            'orders' => 'orders', 'order_payment_submissions' => 'order_payment_submissions', 'conversation_slots' => 'conversation_slots',
        ]));
    }
}
