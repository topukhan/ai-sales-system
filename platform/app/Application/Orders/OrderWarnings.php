<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use Illuminate\Support\Collection;

/**
 * What a member should see before approving a pending order. Worked out when looked at, never stored; it refuses
 * nothing and reserves nothing.
 */
final class OrderWarnings
{
    /**
     * Gives each order its "warnings".
     *
     * @param  iterable<Order>  $orders  Of one shop, with their items.
     */
    public function add(iterable $orders): void
    {
        $orders = collect($orders);
        $pending = $orders->where('status', OrderStatus::Pending->value);
        $products = $pending->flatMap->items->pluck('product_id')->unique()->values()->all();
        $short = $this->shortProducts($pending->first(), $products);
        $wanted = $this->pendingOrders($pending->first(), $short->keys()->all());
        $twice = $this->referencesUsedTwice($orders);
        foreach ($orders as $order) {
            $warnings = $order->status === OrderStatus::Pending->value
                ? [...$this->advance($order), ...$this->stock($order, $short, $wanted)] : [];
            $order->setAttribute('warnings', [...$warnings, ...$this->references($order, $twice)]);
        }
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return list<string>
     */
    private function referencesUsedTwice(Collection $orders): array
    {
        $first = $orders->first();

        return $first === null ? [] : OrderPaymentSubmission::usedTwice(
            (int) $first->tenant_id, (int) $first->shop_id, $orders->flatMap->paymentSubmissions->pluck('reference_key'),
        );
    }

    /**
     * Also for an order that is not pending any more: money may be counted twice.
     *
     * @param  list<string>  $twice
     * @return list<array<string, mixed>>
     */
    private function references(Order $order, array $twice): array
    {
        return $order->paymentSubmissions->where('status', '!=', OrderPaymentSubmission::REMOVED)->whereIn('reference_key', $twice)
            ->unique('reference_key')->map(static fn (OrderPaymentSubmission $claim): array => $claim->referenceWarning())->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function advance(Order $order): array
    {
        $asked = OrderAdvance::asked($order);
        $received = (string) $order->advance_paid;
        if (! in_array(OrderAdvance::state($asked, $received), ['not_received', 'part_received'], true)) {
            return [];
        }
        $plain = static fn (string $amount): string => (string) preg_replace('/\.00$/', '', $amount);
        $got = bccomp($received, '0', 2) === 0;
        $due = $order->due_amount === null ? '' : ($got ? " The full {$plain($order->due_amount)} stays due." : " {$plain($order->due_amount)} stays due.");
        $advance = $got ? "Advance {$plain($asked)} not received." : "Advance {$plain($asked)}: {$plain($received)} received.";

        return [['code' => 'advance_not_received', 'message' => $advance.$due]];
    }

    /**
     * @param  Collection<int, string>  $short
     * @param  Collection<int, int>  $wanted
     * @return list<array<string, mixed>>
     */
    private function stock(Order $order, Collection $short, Collection $wanted): array
    {
        $warnings = [];
        foreach ($order->items->unique('product_id') as $item) {
            $status = $short->get($item->product_id);
            if ($status === null) {
                continue;
            }
            $others = (int) $wanted->get($item->product_id) - 1;
            $state = $status === AvailabilityStatus::OutOfStock->value ? 'is out of stock' : 'is low on stock';
            $warnings[] = [
                'code' => $status, 'product_id' => (int) $item->product_id, 'other_pending_orders' => $others,
                'message' => "{$item->product_name_snapshot} {$state}. Other pending orders with it: {$others}.",
            ];
        }

        return $warnings;
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, string> Status by product.
     */
    private function shortProducts(?Order $order, array $productIds): Collection
    {
        if ($order === null) {
            return collect();
        }

        return AvailabilityRecord::query()->where('tenant_id', $order->tenant_id)->where('shop_id', $order->shop_id)
            ->whereNull('product_variant_id')->whereIn('product_id', $productIds)
            ->whereIn('status', [AvailabilityStatus::LowStock->value, AvailabilityStatus::OutOfStock->value])
            ->pluck('status', 'product_id');
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, int> Number of pending orders of the shop by product.
     */
    private function pendingOrders(?Order $order, array $productIds): Collection
    {
        if ($order === null || $productIds === []) {
            return collect();
        }

        return OrderItem::query()->where('tenant_id', $order->tenant_id)->whereIn('product_id', $productIds)
            ->whereIn('order_id', Order::query()->select('id')->where('tenant_id', $order->tenant_id)
                ->where('shop_id', $order->shop_id)->where('status', OrderStatus::Pending->value))
            ->groupBy('product_id')->selectRaw('product_id, COUNT(DISTINCT order_id) AS orders')
            ->pluck('orders', 'product_id');
    }
}
