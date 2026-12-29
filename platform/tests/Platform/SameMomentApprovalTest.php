<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\Order;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HoldsLocks;
use Tests\Support\OrdersByAPerson;
use Tests\Support\RequestProcess;

/** Two members act on one order at the same moment, each in a process and database connection of its own. */
class SameMomentApprovalTest extends ShopSetupTestCase
{
    use HoldsLocks;
    use OrdersByAPerson;

    private Order $order;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        $this->takeOver();
        $this->a['conversation']->update(['last_customer_message_at' => now()]);
        $this->admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $this->putJson("{$this->shop}/policy", ['cod_fee' => '10', 'advance_rule' => 'ask', 'advance_amount' => '200'])->assertOk();
    }

    /** @return array<string, array{string, string, string}> */
    public static function pairs(): array
    {
        return [
            'approve, then cancel' => ['approve', 'cancel', 'Owner setup approved this order at %s. It was not cancelled.'],
            'cancel, then approve' => ['cancel', 'approve', 'Owner setup cancelled this order at %s. It was not approved.'],
            'approve, then approve' => ['approve', 'approve', 'Owner setup approved this order at %s. It was not approved again.'],
        ];
    }

    #[DataProvider('pairs')]
    public function test_one_wins_and_the_other_is_told(string $first, string $second, string $message): void
    {
        $this->makeOrder(true);

        $answers = $this->race(fn () => $this->act($this->a['user'], $first), fn () => $this->act($this->admin, $second));

        $this->assertSame([200, 422], array_column($answers, 'status'), json_encode($answers));
        $order = $this->order->fresh();
        $at = ($order->approved_at ?? $order->cancelled_at)->setTimezone('Asia/Dhaka')->format('H:i');
        $this->assertSame(sprintf($message, $at), json_decode($answers[1]['body'], true)['error']);
        $this->assertSame($first === 'approve' ? 'confirmed' : 'cancelled', $order->status);
        $this->assertSame(2, $order->version);
        $this->assertSame(1, AuditLog::query()->whereIn('event', ['order.confirmed', 'order.cancelled'])->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'order.transition_rejected')->count());
        $this->assertOneMessage($first === 'approve' ? 'confirmed your order' : 'has been cancelled');
    }

    /** @return array<string, array{bool}> */
    public static function whoComesFirst(): array
    {
        return ['the first one' => [true], 'the second one' => [false]];
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_charge_filled_in_and_an_approval_with_the_old_total(bool $chargeFirst): void
    {
        $this->makeOrder(false);
        $charge = fn () => $this->send($this->a['user'], 'charges', ['version' => 1, 'delivery_charge' => '60']);
        $approve = fn () => $this->act($this->admin, 'approve');

        $answers = $chargeFirst ? $this->race($charge, $approve) : $this->race($approve, $charge);

        // Approval first finds no total; after the charge it saw an old order. Either way it does not approve.
        $this->assertSame($chargeFirst ? [200, 422] : [422, 200], array_column($answers, 'status'), json_encode($answers));
        $this->assertSame(['pending', '920.00', 2], array_values($this->order->fresh()->only(['status', 'grand_total', 'version'])));
        $this->assertOneMessage('total 920 BDT');
    }

    #[DataProvider('whoComesFirst')]
    public function test_two_checks_of_one_payment_count_once(bool $ownerFirst): void
    {
        $this->makeOrder(true);
        $claim = $this->makeClaim();
        $verify = fn (User $user) => fn () => $this->send($user, "payments/{$claim}/verify", ['verified_amount' => '200']);
        $users = $ownerFirst ? [$this->a['user'], $this->admin] : [$this->admin, $this->a['user']];

        $answers = $this->race($verify($users[0]), $verify($users[1]));

        $this->assertSame([200, 422], array_column($answers, 'status'), json_encode($answers));
        $this->assertSame('200.00', $this->order->fresh()->advance_paid);
        $this->assertSame(1, AuditLog::query()->where('event', 'payment.verified')->count());
    }

    public function test_the_same_check_twice_at_once_is_one_answer(): void
    {
        $this->makeOrder(true);
        $claim = $this->makeClaim();
        $verify = fn () => $this->send($this->a['user'], "payments/{$claim}/verify", ['verified_amount' => '200']);

        $answers = $this->race($verify, $verify);

        $this->assertSame([200, 200], array_column($answers, 'status'), json_encode($answers));
        $this->assertSame('200.00', $this->order->fresh()->advance_paid);
        $this->assertSame(1, AuditLog::query()->where('event', 'payment.verified')->count());
    }

    #[DataProvider('whoComesFirst')]
    public function test_approval_and_a_payment_check_record_the_sum_before_or_after_never_half(bool $verifyFirst): void
    {
        $this->makeOrder(true);
        $claim = $this->makeClaim();
        $verify = fn () => $this->send($this->a['user'], "payments/{$claim}/verify", ['verified_amount' => '200']);
        $approve = fn () => $this->act($this->admin, 'approve');

        $answers = $verifyFirst ? $this->race($verify, $approve) : $this->race($approve, $verify);

        $this->assertSame([200, 200], array_column($answers, 'status'), json_encode($answers));
        $order = $this->order->fresh();
        $this->assertSame(['confirmed', '200.00', '720.00'], array_values($order->only(['status', 'advance_paid', 'due_amount'])));
        $this->assertSame(
            $verifyFirst ? ['received', '200.00'] : ['not_received', '0.00'],
            array_values($order->only(['advance_at_approval', 'advance_received_at_approval'])),
        );
    }

    private function makeOrder(bool $withCharge): void
    {
        $zone = $withCharge ? $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Dhaka', 'charge' => '60'])->json('id') : null;
        $id = $this->orderByForm(['delivery_zone_id' => $zone])->assertCreated()->json('id');
        $this->order = Order::query()->findOrFail($id);
        $this->meta->requests();
    }

    private function makeClaim(): int
    {
        return (int) $this->postJson("{$this->shop}/orders/{$this->order->id}/payments", ['method' => 'bkash'])->assertCreated()->json('id');
    }

    /**
     * Both wait for the order row, which this process holds, so the second one comes while the first is at work.
     *
     * @return list<array{status: int, body: string}>
     */
    private function race(callable $first, callable $second): array
    {
        return $this->whileHolding('orders', ['id' => $this->order->id], [$first(...), $second(...)]);
    }

    private function act(User $user, string $action): RequestProcess
    {
        return $action === 'approve'
            ? $this->send($user, 'confirm', ['version' => 1])
            : $this->send($user, 'cancel', ['version' => 1, 'cancellation_reason' => 'No stock']);
    }

    /** @param  array<string, mixed>  $data */
    private function send(User $user, string $action, array $data): RequestProcess
    {
        return new RequestProcess($user, [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            ['POST', "{$this->shop}/orders/{$this->order->id}/{$action}", $data],
        ]);
    }

    /** "Order received" went out when the order was made; after it, one message about what won. */
    private function assertOneMessage(string $part): void
    {
        $texts = array_values(array_filter($this->meta->texts(), static fn (string $text): bool => ! str_contains($text, 'has been taken')));

        $this->assertCount(1, $texts, json_encode($texts));
        $this->assertStringContainsString($part, $texts[0]);
    }
}
