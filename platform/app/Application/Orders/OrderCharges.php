<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderAmounts;

/**
 * A member fills in a charge that was not set. Only an empty amount can be filled. Once every part is known the server
 * computes the total and sends it. The same request with nothing left to fill sends a total that did not arrive again.
 */
final class OrderCharges
{
    public function __construct(
        private readonly LockedOrder $locked,
        private readonly OrderRefusals $refusals,
        private readonly OrderMessages $messages,
        private readonly OrderAmounts $amounts,
    ) {}

    /** @param  array{delivery_charge?: ?string, cod_fee?: ?string}  $charges  Normalised; an absent one is not filled. */
    public function set(ShopActor $actor, int $orderId, int $version, array $charges): Order
    {
        $charges = array_filter($charges, static fn (?string $charge): bool => $charge !== null);

        return $this->locked->run($actor, $orderId, function (Order $order, Conversation $chat) use ($actor, $version, $charges): Order {
            if (! $this->isRepeated($order, $actor, $version, $charges)) {
                $this->apply($order, $chat, $actor, $version, $charges);
            }

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }

    /** @param  array<string, string>  $charges */
    private function isRepeated(Order $order, ShopActor $actor, int $version, array $charges): bool
    {
        return $charges !== [] && (int) $order->charges_set_by_user_id === $actor->userId && $version === $order->version - 1
            && array_diff_assoc($charges, $order->only(array_keys($charges))) === [];
    }

    /** @param  array<string, string>  $charges */
    private function apply(Order $order, Conversation $chat, ShopActor $actor, int $version, array $charges): void
    {
        if ($order->status !== OrderStatus::Pending->value) {
            $this->refusals->reject($order, $actor, 'invalid_charge_state', 'Charges can be set on a pending order only.');
        }
        $this->refusals->requireVersion($order, $actor, $version, 'Nothing was set.');
        $new = [];
        foreach ($charges as $field => $charge) {
            if ($order->{$field} !== null && bccomp($order->{$field}, $charge, 2) !== 0) {
                $this->refusals->reject($order, $actor, 'charge_already_set', 'This amount is set already and is not changed.');
            }
            if ($order->{$field} === null) {
                $new[$field] = $charge;
            }
        }
        if ($new === []) {
            $this->sendAgain($order, $chat, $actor);

            return;
        }
        $this->fill($order, $actor, $new);
        if ($order->grand_total !== null) {
            $order->update(['total_message_id' => $this->messages->total($chat, $order, $actor)->id]);
        }
    }

    /** @param  array<string, string>  $new */
    private function fill(Order $order, ShopActor $actor, array $new): void
    {
        $order->fill($new);
        if ($order->delivery_charge !== null && $order->cod_fee !== null) {
            $total = bcadd(bcadd(bcsub($order->subtotal, $order->discount, 2), $order->delivery_charge, 2), $order->cod_fee, 2);
            $order->fill(['grand_total' => $total, ...$this->amounts->balance($total, (string) $order->advance_paid, $order->payment_method)]);
            if ($order->payment_method === 'prepaid') {
                $order->advance_amount = $total;
            }
        }
        $order->fill(['charges_set_by_user_id' => $actor->userId, 'version' => $order->version + 1])->save();
        AuditLog::record(new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.charges_set', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $actor->userId, shopId: (int) $order->shop_id, metadata: $new + ['grand_total' => $order->grand_total],
        ));
    }

    private function sendAgain(Order $order, Conversation $chat, ShopActor $actor): void
    {
        if ($order->total_message_id === null) {
            $this->refusals->reject($order, $actor, 'nothing_to_set', 'Enter a charge that is not set yet.');
        }
        $state = MessageDelivery::query()->where('message_id', $order->total_message_id)->first()?->state;
        if ($state !== null && ($state->isSent() || $state->isOnItsWay())) {
            return;
        }
        $order->update(['total_message_id' => $this->messages->total($chat, $order, $actor)->id]);
    }
}
