<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditedTransaction;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;

/** The approval of an order. Orders are created by OrderAcceptance only. */
final class OrderService
{
    public function __construct(private readonly AuditedTransaction $transaction) {}

    public function confirmOrder(int $tenantId, int $shopId, int $orderId, int $actorUserId): Order
    {
        return $this->transaction->run(function () use ($tenantId, $shopId, $orderId, $actorUserId): Order {
            $order = $this->lockOrder($tenantId, $shopId, $orderId);

            if ($order->status !== OrderStatus::Pending->value) {
                $this->reject($order, $actorUserId, 'invalid_confirm_state', "Cannot confirm order in [{$order->status}] status.");
            }

            if ($order->grand_total === null) {
                $this->reject($order, $actorUserId, 'amounts_not_set', 'The total of this order is not set, so it cannot be confirmed.');
            }

            // P04: unverified or pending payment MUST block confirmation.
            if (in_array($order->payment_status, [PaymentStatus::AwaitingPayment->value, PaymentStatus::ProofSubmitted->value], true)) {
                $this->reject($order, $actorUserId, 'payment_not_verified', 'Payment must be verified by Owner or Admin before confirming order.');
            }

            // The approval never fills in the customer's yes.
            if ($order->customer_yes_source === null) {
                $this->reject($order, $actorUserId, 'no_customer_yes', 'There is no record that the customer agreed, so this order cannot be confirmed.');
            }

            $order->update(['status' => OrderStatus::Confirmed->value]);

            $this->audit($order, $actorUserId, 'order.confirmed', [
                'grand_total' => (string) $order->grand_total,
                'payment_status' => (string) $order->payment_status,
            ]);

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }

    private function lockOrder(int $tenantId, int $shopId, int $orderId): Order
    {
        return Order::query()
            ->where('id', $orderId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function reject(Order $order, ?int $actorUserId, string $reason, string $message): never
    {
        throw new OrderDomainException($message, 422, $this->entry($order, $actorUserId, 'order.transition_rejected', ['reason' => $reason]));
    }

    /** @param array<string, mixed> $metadata */
    private function audit(Order $order, ?int $actorUserId, string $event, array $metadata): void
    {
        AuditLog::record($this->entry($order, $actorUserId, $event, $metadata));
    }

    /** @param array<string, mixed> $metadata */
    private function entry(Order $order, ?int $actorUserId, string $event, array $metadata): AuditEntry
    {
        return new AuditEntry(
            tenantId: (int) $order->tenant_id,
            event: $event,
            subjectType: 'order',
            subjectId: (int) $order->id,
            actorUserId: $actorUserId,
            shopId: (int) $order->shop_id,
            metadata: $metadata,
        );
    }
}
