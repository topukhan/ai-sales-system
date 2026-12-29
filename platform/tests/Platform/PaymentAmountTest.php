<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a person says really arrived. The order is 920, cash on delivery. */
class PaymentAmountTest extends ApprovalTestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function noAmount(): array
    {
        return ['none' => [[]], 'empty' => [['verified_amount' => '']], 'zero' => [['verified_amount' => '0']], 'below' => [['verified_amount' => '-5']]];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('noAmount')]
    public function test_without_an_amount_above_zero_nothing_changes(array $data): void
    {
        $order = $this->order();
        $claim = (int) $this->postJson($this->orderUrl($order).'/payments', ['method' => 'bkash', 'submitted_amount' => 500])->json('id');

        $this->verify($order, $claim, $data)->assertUnprocessable();

        $this->assertSame(['0.00', '920.00'], array_values($order->fresh()->only(['advance_paid', 'due_amount'])));
        $this->assertSame('submitted', OrderPaymentSubmission::query()->findOrFail($claim)->status);
    }

    /** @return array<string, array{list<string>, string, string, string}> */
    public static function amounts(): array
    {
        return [
            'less than the total' => [['300'], '300.00', '620.00', '0.00'],
            'the total' => [['920'], '920.00', '0.00', '0.00'],
            'more than the total' => [['1000'], '1000.00', '0.00', '80.00'],
            'in parts' => [['300.50', '619.50'], '920.00', '0.00', '0.00'],
            'in parts over the total' => [['900', '30.10'], '930.10', '0.00', '10.10'],
        ];
    }

    /** @param  list<string>  $amounts */
    #[DataProvider('amounts')]
    public function test_paid_due_cod_and_overpaid_follow_from_the_verified_amounts(array $amounts, string $paid, string $due, string $over): void
    {
        $order = $this->order();
        foreach ($amounts as $amount) {
            $claim = $this->claim($order);
            $this->verify($order, $claim, ['verified_amount' => $amount])->assertOk();
            $this->assertSame(number_format((float) $amount, 2, '.', ''), OrderPaymentSubmission::query()->findOrFail($claim)->verified_amount);
        }

        $this->getJson($this->orderUrl($order))->assertJsonPath('advance_paid', $paid)->assertJsonPath('due_amount', $due)
            ->assertJsonPath('cod_collectible', $due)->assertJsonPath('overpaid_amount', $over)
            ->assertJsonPath('payment_status', 'verified')->assertJsonPath('version', 1);
    }

    public function test_a_payment_counts_once_and_a_rejected_one_not_at_all(): void
    {
        $order = $this->order();
        $claim = $this->claim($order);
        $this->verify($order, $claim, ['verified_amount' => '300'])->assertOk();
        // The same request again gets the same answer.
        $this->verify($order, $claim, ['verified_amount' => '300.00'])->assertOk()->assertJsonPath('advance_paid', '300.00');
        $this->verify($order, $claim, ['verified_amount' => '400'])->assertUnprocessable();
        $this->verify($order, $claim, ['decision' => 'rejected', 'rejection_reason' => 'no'])->assertUnprocessable();
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $this->signIn($admin, $this->a['tenant']->id);
        $this->verify($order, $claim, ['verified_amount' => '300'])->assertUnprocessable()
            ->assertJsonPath('error', fn (string $error): bool => str_starts_with($error, 'Owner msg verified this payment at '));

        $second = $this->claim($order, 'TRX2');
        $this->assertSame('proof_submitted', $order->fresh()->payment_status);
        $this->verify($order, $second, ['decision' => 'rejected', 'rejection_reason' => 'Not found'])->assertOk()
            ->assertJsonPath('advance_paid', '300.00')->assertJsonPath('payment_status', 'verified');
        $this->assertSame(1, AuditLog::query()->where('event', 'payment.verified')->count());
    }
}
