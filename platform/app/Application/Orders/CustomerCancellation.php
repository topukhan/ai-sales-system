<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\ServerTexts;
use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;

/** The customer cancels a pending order, after they said yes to the question about it. */
final class CustomerCancellation
{
    public const CANCELLED = 'order_cancelled';

    public const ALREADY = 'order_already_cancelled';

    public function __construct(
        private readonly OrderLock $lock,
        private readonly ReplaceableOrders $orders,
        private readonly OrderDrafts $drafts,
        private readonly Outbox $outbox,
    ) {}

    /** The order is locked and was found replaceable. "Cancelled" is saved with it, so it is told whatever follows. */
    public function cancel(Conversation $chat, Order $order): void
    {
        $this->orders->cancel($order, ReplaceableOrders::BY_REQUEST);
        $draft = $this->drafts->of($chat);
        if ($draft->replaces_order_id === (int) $order->id) {
            $this->drafts->clear($draft);
        }
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $this->outbox->add($chat, MessageOrigin::System, OrderTexts::get(OrderTexts::CANCELLED, $language, [':order' => (string) $order->id]), [
            'order_id' => $order->id,
            'client_message_id' => "order_cancelled:{$order->id}",
            'metadata' => ['kind' => 'order_cancelled'],
        ]);
    }

    /**
     * "Yes, cancel" was pressed; $messageId is the press. It needs no AI.
     *
     * @return ?string What became of it, or why only a person may do it; null when the press says nothing here.
     */
    public function byButton(int $tenantId, int $shopId, int $conversationId, int $messageId, int $orderId): ?string
    {
        return $this->lock->run($tenantId, $shopId, $conversationId, function (Conversation $chat) use ($messageId, $orderId): ?string {
            $order = $this->orders->lock($chat, $orderId);
            if ($order === null || ! $this->isWithAi($chat) || $order->cancel_requested_message_id === null
                || Message::customerWroteAfter($chat, $messageId)) {
                return null;
            }
            if ($order->status === OrderStatus::Cancelled->value) {
                return self::ALREADY;
            }
            $conflict = $this->orders->blockedBy($order);
            if ($conflict !== null) {
                return $conflict;
            }
            $this->cancel($chat, $order);

            return self::CANCELLED;
        });
    }

    /** "No, keep it": the question is taken back, so no later yes counts for it. */
    public function keep(int $tenantId, int $shopId, int $conversationId, int $orderId): ?Order
    {
        return $this->lock->run($tenantId, $shopId, $conversationId, function (Conversation $chat) use ($orderId): ?Order {
            $order = $this->orders->lock($chat, $orderId);
            if ($order === null || ! $this->isWithAi($chat)) {
                return null;
            }
            $order->update(['cancel_requested_message_id' => null]);

            return $order;
        });
    }

    private function isWithAi(Conversation $chat): bool
    {
        return $chat->inbox_status !== InboxStatus::Closed->value && $chat->handling_mode === HandlingMode::Ai->value;
    }
}
