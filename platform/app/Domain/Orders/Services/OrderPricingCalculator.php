<?php

declare(strict_types=1);

namespace App\Domain\Orders\Services;

use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\ShopPolicy;

final class OrderPricingCalculator
{
    /** @var list<string> */
    public const ALLOWED_PAYMENT_METHODS = ['cod', 'partial_advance', 'bkash', 'nagad', 'prepaid'];

    /**
     * Computes server-authoritative order totals strictly with bcmath (scale 2).
     * Never trusts client/AI prices, discounts, delivery charges, or payment statuses.
     *
     * @param  list<array{unit_price: string, quantity: int}>  $lines
     * @return array{
     *   subtotal: string,
     *   discount: string,
     *   delivery_charge: string,
     *   cod_fee: string,
     *   grand_total: string,
     *   advance_paid: string,
     *   due_amount: string,
     *   cod_collectible: string,
     *   payment_status: string
     * }
     */
    public function calculate(array $lines, ?ShopPolicy $policy, ?DeliveryZone $zone, string $paymentMethod): array
    {
        if ($lines === []) {
            throw new OrderDomainException('Order must contain at least one item.', 422);
        }

        if (! in_array($paymentMethod, self::ALLOWED_PAYMENT_METHODS, true)) {
            throw new OrderDomainException('Unsupported payment method.', 422);
        }

        $codEnabled = $policy !== null ? (bool) $policy->cod_enabled : true;
        if ($paymentMethod === 'cod' && ! $codEnabled) {
            throw new OrderDomainException('Cash on delivery is disabled for this shop.', 422);
        }

        $subtotal = '0.00';
        foreach ($lines as $line) {
            $lineTotal = bcmul($line['unit_price'], (string) $line['quantity'], 2);
            $subtotal = bcadd($subtotal, $lineTotal, 2);
        }

        $freeThreshold = $policy?->free_delivery_threshold !== null
            ? number_format((float) $policy->free_delivery_threshold, 2, '.', '')
            : null;

        $zoneCharge = $zone !== null ? number_format((float) $zone->charge, 2, '.', '') : '0.00';
        $deliveryCharge = ($freeThreshold !== null && bccomp($subtotal, $freeThreshold, 2) >= 0)
            ? '0.00'
            : $zoneCharge;

        $policyCodFee = $policy?->cod_fee !== null ? number_format((float) $policy->cod_fee, 2, '.', '') : '0.00';
        $codFee = in_array($paymentMethod, ['cod', 'partial_advance'], true) ? $policyCodFee : '0.00';

        $discount = '0.00';
        $grandTotal = bcadd(bcadd($subtotal, $deliveryCharge, 2), $codFee, 2);
        $advancePaid = '0.00';
        $dueAmount = $grandTotal;

        $advanceMode = (string) ($policy?->advance_payment_mode ?? 'none');
        $requiresAdvance = $paymentMethod !== 'cod' || ($advanceMode !== '' && $advanceMode !== 'none');
        $paymentStatus = $requiresAdvance
            ? PaymentStatus::AwaitingPayment->value
            : PaymentStatus::NotRequired->value;

        $codCollectible = in_array($paymentMethod, ['cod', 'partial_advance'], true) ? $dueAmount : '0.00';

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'delivery_charge' => $deliveryCharge,
            'cod_fee' => $codFee,
            'grand_total' => $grandTotal,
            'advance_paid' => $advancePaid,
            'due_amount' => $dueAmount,
            'cod_collectible' => $codCollectible,
            'payment_status' => $paymentStatus,
        ];
    }
}
