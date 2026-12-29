<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** An amount nobody set is empty, never 0.00, and nothing that is summed from it has a value. */
class OrderAmountsTest extends ShopSetupTestCase
{
    /**
     * Each cell of the table: settings, area charge, method, then delivery charge, fee and total.
     *
     * @return array<string, array{?array<string, mixed>, ?string, string, ?string, ?string, ?string}>
     */
    public static function cells(): array
    {
        $fee = ['cod_enabled' => true, 'cod_fee' => '10.00'];
        $free = $fee + ['free_delivery_enabled' => true, 'free_delivery_threshold' => '1200.00'];

        return [
            'area and fee' => [$fee, '60.00', 'cod', '60.00', '10.00', '1270.00'],
            'area charge typed 0' => [$fee, '0.00', 'cod', '0.00', '10.00', '1210.00'],
            'no area' => [$fee, null, 'cod', null, '10.00', null],
            'free limit reached, no area' => [$free, null, 'cod', '0.00', '10.00', '1210.00'],
            'free limit reached, area' => [$free, '60.00', 'cod', '0.00', '10.00', '1210.00'],
            'free limit not reached' => [['free_delivery_threshold' => '1200.01'] + $free, '60.00', 'cod', '60.00', '10.00', '1270.00'],
            'free delivery off' => [['free_delivery_enabled' => false] + $free, '60.00', 'cod', '60.00', '10.00', '1270.00'],
            'fee typed 0' => [['cod_fee' => '0.00'] + $fee, '60.00', 'cod', '60.00', '0.00', '1260.00'],
            'fee never saved' => [['cod_enabled' => true], '60.00', 'cod', '60.00', null, null],
            'no payment settings' => [null, '60.00', 'cod', '60.00', null, null],
            'prepaid needs no fee' => [['cod_enabled' => true], '60.00', 'prepaid', '60.00', '0.00', '1260.00'],
            'prepaid without an area' => [$fee, null, 'prepaid', null, '0.00', null],
            'nothing set' => [null, null, 'cod', null, null, null],
        ];
    }

    /** @param  ?array<string, mixed>  $settings */
    #[DataProvider('cells')]
    public function test_every_amount_is_known_or_empty(?array $settings, ?string $charge, string $method, ?string $delivery, ?string $fee, ?string $total): void
    {
        $amounts = $this->amounts($settings, $charge, $method);

        $this->assertSame(
            ['1200.00', $delivery, $fee, $total, $total, $total === null ? null : ($method === 'cod' ? $total : '0.00')],
            array_values(array_intersect_key($amounts, array_flip(['subtotal', 'delivery_charge', 'cod_fee', 'grand_total', 'due_amount', 'cod_collectible']))),
        );
    }

    public function test_an_advance_is_never_more_than_the_total_or_else_the_products(): void
    {
        $asked = static fn (string $amount): array => ['cod_fee' => '10.00', 'advance_rule' => 'ask', 'advance_amount' => $amount];

        $this->assertSame('200.00', $this->amounts($asked('200.00'), '60.00')['advance_amount']);
        $this->assertSame('1270.00', $this->amounts($asked('5000.00'), '60.00')['advance_amount']);
        $this->assertSame('1200.00', $this->amounts($asked('5000.00'), null)['advance_amount']);
        $this->assertNull($this->amounts(['advance_rule' => 'off'], '60.00')['advance_amount']);
        $this->assertNull($this->amounts(null, '60.00')['advance_rule']);
        // Prepaid asks for the whole total, so for nothing known while the total is not.
        $this->assertSame('1260.00', $this->amounts($asked('200.00'), '60.00', 'prepaid')['advance_amount']);
        $this->assertNull($this->amounts($asked('200.00'), null, 'prepaid')['advance_amount']);
    }

    public function test_only_a_required_advance_or_prepayment_waits_for_money(): void
    {
        foreach (['off' => 'not_required', 'ask' => 'not_required', 'required' => 'awaiting_payment'] as $rule => $status) {
            $this->assertSame($status, $this->amounts(['advance_rule' => $rule, 'advance_amount' => '200.00'], '60.00')['payment_status'], $rule);
        }
        $this->assertSame('awaiting_payment', $this->amounts(null, '60.00', 'prepaid')['payment_status']);
    }

    public function test_decimals_are_exact_and_due_never_goes_below_zero(): void
    {
        $lines = [['unit_price' => '0.10', 'quantity' => 3], ['unit_price' => '19.99', 'quantity' => 7]];
        $amounts = (new OrderAmounts)->calculate($lines, new ShopPolicy(['cod_fee' => '0.07']), new DeliveryZone(['charge' => '0.01']), 'cod');

        $this->assertSame(['140.23', '140.31'], [$amounts['subtotal'], $amounts['grand_total']]);
        $this->assertSame(['due_amount' => '0.00', 'cod_collectible' => '0.00'], (new OrderAmounts)->balance('100.00', '100.50', 'cod'));
        $this->assertSame(['due_amount' => null, 'cod_collectible' => null], (new OrderAmounts)->balance(null, '50.00', 'cod'));
    }

    public function test_only_cash_on_delivery_and_prepaid_are_methods(): void
    {
        foreach (['partial_advance', 'bkash', 'nagad', ''] as $method) {
            try {
                $this->amounts(null, null, $method);
                $this->fail("{$method} was accepted.");
            } catch (OrderDomainException $e) {
                $this->assertSame(422, $e->httpStatus);
            }
        }
        $this->expectException(OrderDomainException::class);
        $this->amounts(['cod_enabled' => false], '60.00');
    }

    public function test_an_order_with_an_unknown_amount_stores_it_empty_and_is_not_confirmed(): void
    {
        $id = $this->order()->assertCreated()->assertJsonPath('delivery_charge', null)->assertJsonPath('cod_fee', null)
            ->assertJsonPath('grand_total', null)->assertJsonPath('due_amount', null)->assertJsonPath('cod_collectible', null)
            ->assertJsonPath('normalized_phone', '+8801711000009')->json('id');

        $this->postJson("{$this->shop}/orders/{$id}/confirm")->assertUnprocessable();
        $this->assertSame('pending', Order::query()->findOrFail($id)->status);
        $this->getJson("{$this->shop}/orders/{$id}")->assertOk()->assertJsonPath('grand_total', null);
    }

    public function test_a_payment_on_an_order_without_a_total_needs_its_amount(): void
    {
        $id = $this->order(['payment_method' => 'prepaid'])->assertCreated()->json('id');
        $payment = $this->postJson("{$this->shop}/orders/{$id}/payments", ['method' => 'bkash', 'reference' => 'T1'])->assertCreated()->json('id');
        $verify = "{$this->shop}/orders/{$id}/payments/{$payment}/verify";

        $this->postJson($verify, ['decision' => 'verified'])->assertUnprocessable();
        $this->postJson($verify, ['decision' => 'verified', 'verified_amount' => '0'])->assertUnprocessable();
        $this->postJson($verify, ['decision' => 'verified', 'verified_amount' => '500'])->assertOk()
            ->assertJsonPath('advance_paid', '500.00')->assertJsonPath('due_amount', null)->assertJsonPath('cod_collectible', null);
    }

    public function test_the_database_refuses_a_total_that_does_not_fit_its_parts(): void
    {
        $id = $this->a['order']->id;
        $refused = [
            'total without a charge' => ['delivery_charge' => null],
            'total without a fee' => ['cod_fee' => null],
            'no total although all parts are known' => ['grand_total' => null],
            'confirmed without a total' => ['status' => 'confirmed', 'delivery_charge' => null, 'grand_total' => null],
        ];
        foreach ($refused as $case => $values) {
            try {
                Order::query()->whereKey($id)->update($values);
                $this->fail("Stored: {$case}.");
            } catch (QueryException $e) {
                $this->assertContains((int) $e->errorInfo[1], [3819, 4025], $case);
            }
        }
        $this->assertSame(1, Order::query()->whereKey($id)->update(['delivery_charge' => null, 'grand_total' => null]));
    }

    /**
     * @param  ?array<string, mixed>  $settings
     * @return array<string, ?string>
     */
    private function amounts(?array $settings, ?string $charge, string $method = 'cod'): array
    {
        return (new OrderAmounts)->calculate(
            [['unit_price' => '600.00', 'quantity' => 2]],
            $settings === null ? null : new ShopPolicy($settings),
            $charge === null ? null : new DeliveryZone(['charge' => $charge]),
            $method,
        );
    }

    /** @param  array<string, mixed>  $extra */
    private function order(array $extra = []): TestResponse
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->firstOrCreate(
            ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'product_id' => $this->a['product']->id],
            ['status' => 'in_stock'],
        );

        return $this->postJson("{$this->shop}/orders", $extra + [
            'conversation_id' => $this->a['conversation']->id, 'idempotency_key' => 'amounts', 'customer_name' => 'Buyer',
            'phone' => '০১৭১১-০০০০০৯', 'delivery_address' => 'Dhaka', 'payment_method' => 'cod',
            'items' => [['product_id' => $this->a['product']->id, 'quantity' => 1]],
        ]);
    }
}
