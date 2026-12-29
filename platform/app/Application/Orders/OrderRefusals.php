<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\Shop;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/** Why a change of an order is not made, in words for the member, and on record. */
final class OrderRefusals
{
    public function reject(Order $order, ShopActor $actor, string $reason, string $message, int $status = 422): never
    {
        throw new OrderDomainException($message, $status, new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.transition_rejected', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $actor->userId, shopId: (int) $order->shop_id, metadata: ['reason' => $reason],
        ));
    }

    /** The member saw the order as it is now, or nothing happens. */
    public function requireVersion(Order $order, ShopActor $actor, int $version, string $notDone): void
    {
        if ($version === $order->version) {
            return;
        }
        $happened = $order->status === OrderStatus::Confirmed->value
            ? $this->approved($order)
            : 'The order changed after you looked at it, for example its total. Look at it again.';

        $this->reject($order, $actor, 'stale_version', "{$happened} {$notDone}");
    }

    public function approved(Order $order): string
    {
        return $order->approved_by_user_id === null ? 'This order is already approved.'
            : "{$this->nameOf($order->approved_by_user_id)} approved this order at {$this->time($order, $order->approved_at)}.";
    }

    public function cancelled(Order $order): string
    {
        if ($order->cancellation_code === ReplaceableOrders::REPLACED) {
            $new = Order::query()->where('tenant_id', $order->tenant_id)->where('replaces_order_id', $order->id)->value('id');

            return "The customer changed this order at {$this->time($order, $order->cancelled_at)}: order #{$new} replaces it.";
        }
        if ($order->cancellation_code === ReplaceableOrders::BY_REQUEST) {
            return "The customer cancelled this order at {$this->time($order, $order->cancelled_at)}.";
        }

        return $order->cancelled_by_user_id === null ? 'Order is already cancelled.'
            : "{$this->nameOf($order->cancelled_by_user_id)} cancelled this order at {$this->time($order, $order->cancelled_at)}.";
    }

    public function nameOf(int|string $userId): string
    {
        return (string) (User::query()->whereKey($userId)->value('name') ?? 'Somebody');
    }

    /** By the clock of the shop. */
    public function time(Order $order, ?DateTimeInterface $at): string
    {
        $zone = (string) Shop::query()->where('tenant_id', $order->tenant_id)->whereKey($order->shop_id)->value('timezone');

        return Carbon::instance($at ?? now())->setTimezone($zone)->format('H:i');
    }
}
