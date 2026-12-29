<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\AvailabilityRecord;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The merchant chooses off, ask or required. "Ask" is a wish, so orders must treat it exactly like "off".
 */
class AdvanceRuleTest extends ShopSetupTestCase
{
    /** @return array<string, array{string, string, int}> */
    public static function rules(): array
    {
        return [
            'off' => ['off', 'not_required', 200],
            'ask never blocks' => ['ask', 'not_required', 200],
            'required' => ['required', 'awaiting_payment', 422],
        ];
    }

    #[DataProvider('rules')]
    public function test_what_a_cash_on_delivery_order_does_under_each_rule(string $rule, string $paymentStatus, int $confirmStatus): void
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'product_id' => $this->a['product']->id, 'status' => 'in_stock',
        ]);
        $this->save($rule);
        $zoneId = $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Dhaka', 'charge' => '0'])->assertCreated()->json('id');

        $order = $this->postJson("{$this->shop}/orders", [
            'conversation_id' => $this->a['conversation']->id, 'idempotency_key' => 'advance', 'customer_name' => 'Buyer', 'phone' => '01711000009',
            'delivery_address' => 'Dhaka', 'delivery_zone_id' => $zoneId, 'payment_method' => 'cod', 'items' => [['product_id' => $this->a['product']->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('payment_status', $paymentStatus)->assertJsonPath('due_amount', '850.00');

        $this->postJson("{$this->shop}/orders/{$order->json('id')}/confirm")->assertStatus($confirmStatus);
    }

    private function save(string $rule): void
    {
        $this->putJson("{$this->shop}/policy", [
            'cod_enabled' => true, 'cod_fee' => '0', 'advance_rule' => $rule, 'advance_amount' => $rule === 'off' ? null : '200',
        ])->assertOk();
        $this->setupPage()->assertJsonPath('policy.advance_rule', $rule)->assertJsonPath('policy.advance_amount', $rule === 'off' ? null : '200.00');
    }
}
