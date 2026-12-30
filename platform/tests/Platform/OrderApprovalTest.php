<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;

/** Approving, cancelling and filling in a missing charge: rules 1, 2 and 4. */
class OrderApprovalTest extends ApprovalTestCase
{
    public function test_approval_needs_the_version_stores_who_and_why_and_tells_the_customer(): void
    {
        $order = $this->order();
        $sent = count($this->meta->texts());
        $this->postJson($this->orderUrl($order).'/confirm')->assertUnprocessable();
        $this->approve($order, ['version' => 7])->assertUnprocessable()->assertJsonStructure(['error']);
        $this->assertSame([], $this->textsAfter($sent));

        $this->approve($order, ['version' => 1, 'note' => 'Called him'])->assertOk()->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('version', 2)->assertJsonPath('approval_note', 'Called him')
            ->assertJsonPath('approved_by_user_id', $this->a['user']->id)->assertJsonPath('advance_at_approval', 'not_asked');
        $this->assertNotNull($order->fresh()->approved_at);
        $this->assertSame(["Our team has confirmed your order #{$order->id}."], $this->textsAfter($sent));

        // The same request again, as a double click sends it, gets the first result and nothing is sent twice.
        $this->approve($order, ['version' => 1, 'note' => 'Called him'])->assertOk()->assertJsonPath('version', 2);
        $this->assertCount(1, $this->textsAfter($sent));
        $this->assertSame(1, AuditLog::query()->where('event', 'order.confirmed')->count());

        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $this->signIn($admin, $this->a['tenant']->id);
        $at = $order->fresh()->approved_at->setTimezone('Asia/Dhaka')->format('H:i');
        $this->approve($order)->assertUnprocessable()
            ->assertJsonPath('error', "Owner msg approved this order at {$at}. It was not approved again.");
    }

    public function test_an_approved_order_is_cancelled_only_with_the_version_that_shows_it_and_without_a_reason_to_the_customer(): void
    {
        $order = $this->order();
        $this->approve($order)->assertOk();
        $sent = count($this->meta->texts());
        $at = $order->fresh()->approved_at->setTimezone('Asia/Dhaka')->format('H:i');

        $this->cancel($order, ['version' => 1])->assertUnprocessable()
            ->assertJsonPath('error', "Owner msg approved this order at {$at}. It was not cancelled.");
        $this->postJson($this->orderUrl($order).'/cancel', ['cancellation_reason' => 'x'])->assertUnprocessable();
        $this->assertSame('confirmed', $order->fresh()->status);

        $this->cancel($order, ['version' => 2])->assertOk()->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('cancellation_code', 'merchant')->assertJsonPath('cancelled_by_user_id', $this->a['user']->id)
            ->assertJsonPath('cancellation_reason', 'Out of cloth')->assertJsonPath('version', 3);
        $this->cancel($order, ['version' => 2])->assertOk();
        // The customer is told once, and never why.
        $this->assertSame(["Your order #{$order->id} has been cancelled."], $this->textsAfter($sent));

        $at = $order->fresh()->cancelled_at->setTimezone('Asia/Dhaka')->format('H:i');
        $this->approve($order, ['version' => 1])->assertUnprocessable()
            ->assertJsonPath('error', "Owner msg cancelled this order at {$at}. It was not approved.");
    }

    public function test_approval_needs_the_evidence_of_a_yes_and_never_fills_it_in(): void
    {
        $order = $this->order();
        $order->update(['customer_yes_source' => null, 'customer_yes_member_id' => null, 'customer_yes_note' => null, 'customer_confirmed_at' => null]);

        $this->approve($order)->assertUnprocessable();

        $this->assertSame(['pending', null, null], array_values($order->fresh()->only(['status', 'customer_yes_source', 'customer_confirmed_at'])));
        $this->assertSame(['no_customer_yes'], AuditLog::query()->where('event', 'order.transition_rejected')->get()->pluck('metadata.reason')->all());
    }

    public function test_a_missing_charge_is_filled_in_the_total_is_sent_and_then_the_order_is_approved(): void
    {
        $order = $this->order(['delivery_zone_id' => null]);
        $sent = count($this->meta->texts());
        $this->approve($order)->assertUnprocessable();

        $this->setCharges($order, ['cod_fee' => '5'])->assertUnprocessable();
        $this->setCharges($order, ['delivery_charge' => '-1'])->assertUnprocessable();
        $this->setCharges($order, ['delivery_charge' => '80', 'version' => 9])->assertUnprocessable();
        $this->assertNull($order->fresh()->delivery_charge);

        $this->setCharges($order, ['delivery_charge' => '80'])->assertOk()->assertJsonPath('delivery_charge', '80.00')
            ->assertJsonPath('grand_total', '940.00')->assertJsonPath('due_amount', '940.00')
            ->assertJsonPath('cod_collectible', '940.00')->assertJsonPath('version', 2);
        $this->assertSame(["Order #{$order->id}: delivery 80 BDT, total 940 BDT."], $this->textsAfter($sent));
        // The same request again, and the approval of what was seen before the total existed.
        $this->setCharges($order, ['delivery_charge' => '80', 'version' => 1])->assertOk()->assertJsonPath('version', 2);
        $this->assertCount(1, $this->textsAfter($sent));
        $this->approve($order, ['version' => 1])->assertUnprocessable();
        // What is set is not changed.
        $this->setCharges($order, ['delivery_charge' => '90'])->assertUnprocessable();

        $this->approve($order)->assertOk()->assertJsonPath('total_told_at', null);
        $this->assertSame(1, AuditLog::query()->where('event', 'order.charges_set')->count());
    }

    public function test_one_charge_of_two_leaves_the_total_empty_and_zero_must_be_typed(): void
    {
        $this->a['shop']->policy()->update(['cod_fee' => null]);
        $order = $this->order(['delivery_zone_id' => null]);
        $sent = count($this->meta->texts());

        $this->setCharges($order, ['delivery_charge' => ''])->assertUnprocessable();
        $this->setCharges($order, ['delivery_charge' => '0'])->assertOk()->assertJsonPath('delivery_charge', '0.00')
            ->assertJsonPath('cod_fee', null)->assertJsonPath('grand_total', null)->assertJsonPath('version', 2);
        $this->assertSame([], $this->textsAfter($sent));
        $this->setCharges($order, ['cod_fee' => '20'])->assertOk()->assertJsonPath('grand_total', '870.00')->assertJsonPath('version', 3);
        $this->assertSame(["Order #{$order->id}: delivery 0 BDT, total 870 BDT."], $this->textsAfter($sent));
    }

    public function test_a_prepaid_order_asks_for_the_whole_total_once_it_is_known(): void
    {
        $order = $this->order(['delivery_zone_id' => null, 'payment_method' => 'prepaid']);
        $this->assertNull($order->advance_amount);

        $this->setCharges($order, ['delivery_charge' => '60'])->assertOk()->assertJsonPath('advance_amount', '910.00')
            ->assertJsonPath('cod_collectible', '0.00');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function sendingThatProvesNothing(): array
    {
        return [
            'pending' => [['do' => 'refuse', 'code' => 4, 'subcode' => null, 'status' => 400], 'failed_retryable'],
            'failed' => [FakeMeta::refuse(100), 'failed_permanent'],
            'unknown' => [['do' => 'close'], 'unknown'],
        ];
    }

    /** @param  array<string, mixed>  $step */
    #[DataProvider('sendingThatProvesNothing')]
    public function test_a_total_that_did_not_arrive_does_not_allow_approval_and_can_be_sent_again(array $step, string $state): void
    {
        $order = $this->order(['delivery_zone_id' => null]);
        $sent = count($this->meta->texts());
        $this->meta->plan($step);
        $this->setCharges($order, ['delivery_charge' => '80'])->assertOk();
        $this->assertSame($state, $this->states()[count($this->states()) - 1]);

        $this->approve($order)->assertUnprocessable();
        $this->approve($order, ['total_told_note' => 'by phone'])->assertUnprocessable();
        $this->assertSame('pending', $order->fresh()->status);

        // One that waits is still on its way. Otherwise the same request sends the total again.
        $this->setCharges($order, [])->assertOk()->assertJsonPath('version', 2);
        $this->assertCount($state === 'failed_retryable' ? 1 : 2, $this->textsAfter($sent));
        if ($state !== 'failed_retryable') {
            $this->approve($order)->assertOk();
        }
    }

    public function test_after_24_hours_an_owner_or_admin_tells_the_total_by_phone_and_writes_it_down(): void
    {
        $order = $this->order(['delivery_zone_id' => null]);
        $this->travel(25)->hours();
        $sent = count($this->meta->texts());
        $this->setCharges($order, ['delivery_charge' => '80'])->assertOk();
        $this->assertSame([], $this->textsAfter($sent), 'The window is closed, so the total was not sent.');

        $this->approve($order)->assertUnprocessable();
        $this->approve($order, ['total_told_note' => '  '])->assertUnprocessable();
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $this->signIn($staff, $this->a['tenant']->id);
        $this->approve($order, ['total_told_note' => 'Called'])->assertForbidden();
        $this->assertSame('pending', $order->fresh()->status);

        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $this->signIn($admin, $this->a['tenant']->id);
        $this->approve($order, ['total_told_note' => 'Called, he agreed'])->assertOk()->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('total_told_note', 'Called, he agreed')->assertJsonPath('total_told_by_user_id', $admin->id);
        $this->assertNotNull($order->fresh()->total_told_at);
        $this->assertSame([], $this->textsAfter($sent), 'The approval cannot be sent either.');
    }

    public function test_within_24_hours_the_phone_does_not_replace_the_message(): void
    {
        $order = $this->order(['delivery_zone_id' => null]);
        $this->meta->plan(FakeMeta::refuse(100));
        $this->setCharges($order, ['delivery_charge' => '80'])->assertOk();

        $this->approve($order, ['total_told_note' => 'Called'])->assertUnprocessable();
        $this->assertNull(Order::query()->findOrFail($order->id)->total_told_at);
    }

    public function test_on_a_website_the_saved_total_is_no_proof_and_an_owner_or_admin_writes_that_the_customer_agreed(): void
    {
        $this->customerChat->channel->update(['type' => 'website']);
        $order = $this->order(['delivery_zone_id' => null]);
        $this->setCharges($order, ['delivery_charge' => '80'])->assertOk();

        $this->approve($order)->assertUnprocessable();
        $this->approve($order, ['total_told_note' => '  '])->assertUnprocessable();
        $this->getJson($this->orderUrl($order))->assertJsonPath('total_sent.needs_agreement', true);
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $this->signIn($staff, $this->a['tenant']->id);
        $this->approve($order)->assertUnprocessable();
        $this->approve($order, ['total_told_note' => 'Agreed'])->assertForbidden();
        $this->assertSame('pending', $order->fresh()->status);

        // Within 24 hours too: a website has no such limit.
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $this->signIn($admin, $this->a['tenant']->id);
        $this->approve($order, ['total_told_note' => 'He agreed on the phone'])->assertOk()->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('total_told_note', 'He agreed on the phone')->assertJsonPath('total_told_by_user_id', $admin->id);
    }

    public function test_a_website_order_whose_total_the_customer_saw_in_the_quote_needs_no_note(): void
    {
        $this->customerChat->channel->update(['type' => 'website']);
        $order = $this->order();

        $this->approve($order)->assertOk()->assertJsonPath('total_told_at', null);
    }

    public function test_charges_of_an_order_that_is_not_pending_are_not_touched(): void
    {
        $order = $this->order(['delivery_zone_id' => null]);
        $this->cancel($order)->assertOk();

        $this->setCharges($order, ['delivery_charge' => '80'])->assertUnprocessable();
        $this->assertNull($order->fresh()->delivery_charge);
    }
}
