<?php

declare(strict_types=1);

namespace Tests\Platform;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrdersByAPerson;

/**
 * The merchant chooses off, ask or required. "Ask" is a wish, so orders must treat it exactly like "off".
 */
class AdvanceRuleTest extends ShopSetupTestCase
{
    use OrdersByAPerson;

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
        $this->stockProduct();
        $this->save($rule);
        $zoneId = $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Dhaka', 'charge' => '0'])->assertCreated()->json('id');

        $order = $this->orderByForm(['delivery_zone_id' => $zoneId])->assertCreated()->assertJsonPath('payment_status', $paymentStatus)->assertJsonPath('due_amount', '850.00');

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
