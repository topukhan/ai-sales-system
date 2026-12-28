<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditedTransaction;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\ConversationSlot;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;

final class OrderCancellationService
{
    public function __construct(private readonly AuditedTransaction $transaction) {}

    /**
     * P07 / ADR 0009: Cancel-only lifecycle under lockForUpdate.
     * Clears active conversation order slots and records authoritative _post_cancel_boundary.
     */
    public function cancel(
        int $tenantId,
        int $shopId,
        int $orderId,
        string $reason,
        string $cancelledByType,
        ?int $actorUserId = null,
    ): Order {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new OrderDomainException('cancellation_reason is required.', 422);
        }

        return $this->transaction->run(function () use ($tenantId, $shopId, $orderId, $trimmedReason, $cancelledByType, $actorUserId): Order {
            $order = Order::query()
                ->where('id', $orderId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status === OrderStatus::Cancelled->value) {
                throw new OrderDomainException('Order is already cancelled.', 422, new AuditEntry(
                    tenantId: $tenantId,
                    event: 'order.transition_rejected',
                    subjectType: 'order',
                    subjectId: (int) $order->id,
                    actorUserId: $actorUserId,
                    shopId: $shopId,
                    metadata: ['reason' => 'already_cancelled'],
                ));
            }

            $order->update([
                'status' => OrderStatus::Cancelled->value,
                'cancelled_at' => now(),
                'cancelled_by_type' => $cancelledByType,
                'cancellation_reason' => substr($trimmedReason, 0, 255),
            ]);

            ConversationSlot::query()
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->where('conversation_id', $order->conversation_id)
                ->where('slot_key', '!=', '_post_cancel_boundary')
                ->delete();

            ConversationSlot::query()->updateOrCreate(
                [
                    'conversation_id' => $order->conversation_id,
                    'slot_key' => '_post_cancel_boundary',
                ],
                [
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'slot_value' => ['cancelled_order_id' => (int) $order->id, 'at' => now()->toIso8601String()],
                    'provenance' => 'authoritative',
                    'expires_at' => null,
                ],
            );

            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => $actorUserId !== null ? 'user' : 'system',
                'actor_id' => $actorUserId,
                'event' => 'order.cancelled',
                'subject_type' => 'order',
                'subject_id' => $order->id,
                'metadata' => ['cancelled_by_type' => $cancelledByType],
            ]);

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }
}
