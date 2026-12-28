<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Services\OrderPricingCalculator;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The merchant chooses off, ask or required. Orders only know whether to wait for a payment (advance_payment_mode).
 * "Ask" is a wish, so orders must treat it exactly like "off".
 */
class AdvanceRuleTest extends ShopSetupTestCase
{
    /** @return array<string, array{string, string, string, int}> */
    public static function rules(): array
    {
        return [
            'off' => ['off', 'none', 'not_required', 200],
            'ask never blocks' => ['ask', 'none', 'not_required', 200],
            'required' => ['required', 'partial', 'awaiting_payment', 422],
        ];
    }

    #[DataProvider('rules')]
    public function test_what_a_cash_on_delivery_order_does_under_each_rule(string $rule, string $mode, string $paymentStatus, int $confirmStatus): void
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'product_id' => $this->a['product']->id, 'status' => 'in_stock',
        ]);
        $this->save($rule);

        $order = $this->postJson("{$this->shop}/orders", [
            'conversation_id' => $this->a['conversation']->id, 'idempotency_key' => 'advance', 'customer_name' => 'Buyer', 'phone' => '01711000009',
            'delivery_address' => 'Dhaka', 'payment_method' => 'cod', 'items' => [['product_id' => $this->a['product']->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('payment_status', $paymentStatus)->assertJsonPath('due_amount', '850.00');

        $this->postJson("{$this->shop}/orders/{$order->json('id')}/confirm")->assertStatus($confirmStatus);
        $this->assertSame($mode, ShopPolicy::query()->sole()->advance_payment_mode);
    }

    /** @return array<string, array{string, string}> */
    public static function modes(): array
    {
        return array_map(static fn (array $rule): array => array_slice($rule, 0, 2), self::rules());
    }

    #[DataProvider('modes')]
    public function test_totals_and_payment_status_are_what_the_stored_mode_always_gave(string $rule, string $mode): void
    {
        $this->save($rule);
        $this->putJson("{$this->shop}/policy", ['cod_fee' => '20', 'free_delivery_enabled' => true, 'free_delivery_threshold' => '5000'])->assertOk();
        $saved = ShopPolicy::query()->sole();
        $before = new ShopPolicy(['cod_enabled' => true, 'cod_fee' => '20.00', 'free_delivery_threshold' => '5000.00', 'advance_payment_mode' => $mode]);
        $zone = new DeliveryZone(['charge' => '60.00']);
        $calculator = new OrderPricingCalculator;

        foreach (OrderPricingCalculator::ALLOWED_PAYMENT_METHODS as $method) {
            foreach ([1, 10] as $quantity) {
                $lines = [['unit_price' => '850.00', 'quantity' => $quantity]];
                $this->assertSame($calculator->calculate($lines, $before, $zone, $method), $calculator->calculate($lines, $saved, $zone, $method), $method);
            }
        }
    }

    private function save(string $rule): void
    {
        $this->putJson("{$this->shop}/policy", [
            'cod_enabled' => true, 'cod_fee' => '0', 'advance_rule' => $rule, 'advance_amount' => $rule === 'off' ? null : '200',
        ])->assertOk();
        $this->setupPage()->assertJsonPath('policy.advance_rule', $rule)->assertJsonPath('policy.advance_amount', $rule === 'off' ? null : '200.00');
    }
}
