<?php

declare(strict_types=1);

namespace App\Domain\Orders\Services;

use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Enums\AdvanceRule;
use App\Domain\Tenancy\Models\ShopPolicy;

/**
 * Every amount of an order, exact to two decimals. An amount that depends on something nobody set is null, never
 * 0.00, and so is every sum it is part of. Client and AI amounts are never read.
 */
final class OrderAmounts
{
    /** @var list<string> */
    public const PAYMENT_METHODS = ['cod', 'prepaid'];

    private const ZERO = '0.00';

    /**
     * @param  list<array{unit_price: string, quantity: int}>  $lines
     * @param  ?DeliveryZone  $zone  An active area of the shop, or null when it is unknown or not listed.
     * @return array{
     *   subtotal: string, discount: string, delivery_charge: ?string, cod_fee: ?string, grand_total: ?string,
     *   advance_paid: string, due_amount: ?string, cod_collectible: ?string, payment_status: string,
     *   advance_rule: ?string, advance_amount: ?string
     * }
     */
    public function calculate(array $lines, ?ShopPolicy $policy, ?DeliveryZone $zone, string $paymentMethod): array
    {
        $this->refuseWhatCannotBeOrdered($lines, $policy, $paymentMethod);

        $subtotal = self::ZERO;
        foreach ($lines as $line) {
            $subtotal = bcadd($subtotal, bcmul($line['unit_price'], (string) $line['quantity'], 2), 2);
        }
        $delivery = $this->deliveryCharge($subtotal, $policy, $zone);
        $codFee = $paymentMethod === 'cod' ? $this->amount($policy?->cod_fee) : self::ZERO;
        $total = $delivery === null || $codFee === null ? null : bcadd(bcadd($subtotal, $delivery, 2), $codFee, 2);
        $waits = $paymentMethod === 'prepaid' || $policy?->advance_rule === AdvanceRule::Required->value;

        return [
            'subtotal' => $subtotal,
            'discount' => self::ZERO,
            'delivery_charge' => $delivery,
            'cod_fee' => $codFee,
            'grand_total' => $total,
            'advance_paid' => self::ZERO,
            ...$this->balance($total, self::ZERO, $paymentMethod),
            'payment_status' => ($waits ? PaymentStatus::AwaitingPayment : PaymentStatus::NotRequired)->value,
            'advance_rule' => $policy?->advance_rule,
            'advance_amount' => $this->advanceAsked($policy, $paymentMethod, $subtotal, $total),
        ];
    }

    /**
     * What is still to pay, and what of it is collected at the door. Unknown while the total is.
     *
     * @return array{due_amount: ?string, cod_collectible: ?string}
     */
    public function balance(?string $total, string $paid, string $paymentMethod): array
    {
        if ($total === null) {
            return ['due_amount' => null, 'cod_collectible' => null];
        }
        $due = bcsub($total, $paid, 2);
        $due = bccomp($due, self::ZERO, 2) < 0 ? self::ZERO : $due;

        return ['due_amount' => $due, 'cod_collectible' => $paymentMethod === 'cod' ? $due : self::ZERO];
    }

    /** What was paid above the total. Unknown while the total is. */
    public function overpaid(?string $total, string $paid): ?string
    {
        if ($total === null) {
            return null;
        }

        return bccomp($paid, $total, 2) > 0 ? bcsub($paid, $total, 2) : self::ZERO;
    }

    /** @param  list<array{unit_price: string, quantity: int}>  $lines */
    private function refuseWhatCannotBeOrdered(array $lines, ?ShopPolicy $policy, string $paymentMethod): void
    {
        if ($lines === []) {
            throw new OrderDomainException('Order must contain at least one item.', 422);
        }
        if (! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new OrderDomainException('Unsupported payment method.', 422);
        }
        if ($paymentMethod === 'cod' && $policy?->cod_enabled === false) {
            throw new OrderDomainException('Cash on delivery is disabled for this shop.', 422);
        }
    }

    private function deliveryCharge(string $subtotal, ?ShopPolicy $policy, ?DeliveryZone $zone): ?string
    {
        $limit = $policy?->free_delivery_enabled ? $this->amount($policy->free_delivery_threshold) : null;
        if ($limit !== null && bccomp($subtotal, $limit, 2) >= 0) {
            return self::ZERO;
        }

        return $this->amount($zone?->charge);
    }

    /** At most the total, or the products while the total is unknown. Prepaid asks for the whole total. */
    private function advanceAsked(?ShopPolicy $policy, string $paymentMethod, string $subtotal, ?string $total): ?string
    {
        if ($paymentMethod === 'prepaid') {
            return $total;
        }
        $rule = $policy?->advance_rule;
        $amount = $rule === null || $rule === AdvanceRule::Off->value ? null : $this->amount($policy->advance_amount);
        if ($amount === null) {
            return null;
        }
        $most = $total ?? $subtotal;

        return bccomp($amount, $most, 2) > 0 ? $most : $amount;
    }

    private function amount(string|int|float|null $stored): ?string
    {
        return $stored === null ? null : bcadd((string) $stored, '0', 2);
    }
}
