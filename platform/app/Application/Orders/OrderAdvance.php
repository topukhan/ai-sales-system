<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;

/** The advance of an order against what a person checked as arrived. A claim alone counts as not arrived. */
final class OrderAdvance
{
    /** For prepaid the whole total is asked. Null when nothing is. */
    public static function asked(Order $order): ?string
    {
        return $order->payment_method === 'prepaid' ? $order->grand_total : $order->advance_amount;
    }

    public static function received(Order $order): string
    {
        $amounts = OrderPaymentSubmission::query()->where('tenant_id', $order->tenant_id)->where('order_id', $order->id)
            ->where('status', 'verified')->pluck('verified_amount');

        return $amounts->reduce(static fn (string $sum, ?string $amount): string => bcadd($sum, $amount ?? '0', 2), '0.00');
    }

    /** @return string not_asked, received, part_received or not_received */
    public static function state(?string $asked, string $received): string
    {
        return match (true) {
            $asked === null || bccomp($asked, '0', 2) === 0 => 'not_asked',
            bccomp($received, $asked, 2) >= 0 => 'received',
            bccomp($received, '0', 2) > 0 => 'part_received',
            default => 'not_received',
        };
    }
}
