<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationSlot;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;

/** A member cancels an order, also an approved one, seen as it is now. The customer is told that, never why. */
final class OrderCancellationService
{
    public const BY_MERCHANT = 'merchant';

    public function __construct(
        private readonly LockedOrder $locked,
        private readonly OrderRefusals $refusals,
        private readonly OrderMessages $messages,
    ) {}

    public function cancel(ShopActor $actor, int $orderId, int $version, string $reason): Order
    {
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') {
            throw new OrderDomainException('cancellation_reason is required.', 422);
        }

        return $this->locked->run($actor, $orderId, function (Order $order, Conversation $chat) use ($actor, $version, $reason): Order {
            if ($order->status === OrderStatus::Cancelled->value) {
                if (! $this->isRepeated($order, $actor, $version, $reason)) {
                    $this->refusals->reject($order, $actor, 'already_cancelled', $this->refusals->cancelled($order));
                }

                return $order->load(['items', 'paymentSubmissions']);
            }
            $this->refusals->requireVersion($order, $actor, $version, 'It was not cancelled.');
            $order->update([
                'status' => OrderStatus::Cancelled->value, 'version' => $order->version + 1,
                'cancelled_at' => now(), 'cancelled_by_type' => self::BY_MERCHANT, 'cancelled_by_user_id' => $actor->userId,
                'cancellation_code' => self::BY_MERCHANT, 'cancellation_reason' => $reason,
            ]);
            $this->forgetSlots($order);
            $this->record($order, $actor);
            $this->messages->cancelled($chat, $order, $actor);

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }

    private function isRepeated(Order $order, ShopActor $actor, int $version, string $reason): bool
    {
        return (int) $order->cancelled_by_user_id === $actor->userId && $version === $order->version - 1
            && $order->cancellation_reason === $reason;
    }

    /** What the earlier assistant remembered of the chat is over, and it sees where. */
    private function forgetSlots(Order $order): void
    {
        $chat = ['tenant_id' => $order->tenant_id, 'shop_id' => $order->shop_id, 'conversation_id' => $order->conversation_id];
        ConversationSlot::query()->where($chat)->where('slot_key', '!=', '_post_cancel_boundary')->delete();
        ConversationSlot::query()->updateOrCreate(
            ['conversation_id' => $order->conversation_id, 'slot_key' => '_post_cancel_boundary'],
            $chat + [
                'slot_value' => ['cancelled_order_id' => (int) $order->id, 'at' => now()->toIso8601String()],
                'provenance' => 'authoritative',
                'expires_at' => null,
            ],
        );
    }

    private function record(Order $order, ShopActor $actor): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.cancelled', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $actor->userId, shopId: (int) $order->shop_id, metadata: ['cancelled_by_type' => self::BY_MERCHANT],
        ));
    }
}
