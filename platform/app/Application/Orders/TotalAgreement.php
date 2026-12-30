<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\TotalButton;

/**
 * The customer's yes to a total that was filled in after the order. It is evidence only: a person still approves. The
 * order names the press, and the press names the total it was under.
 */
final class TotalAgreement
{
    /** A press counts in the chat of its order only, while the order is pending and the total is the current one. */
    public function fromPress(Conversation $chat, Message $press): void
    {
        $button = TotalButton::pressedIn($press);
        if ($button === null) {
            return;
        }
        $order = Order::query()->where('tenant_id', $chat->tenant_id)->where('shop_id', $chat->shop_id)
            ->where('conversation_id', $chat->id)->whereKey($button->orderId)->lockForUpdate()->first();
        if ($order?->status !== OrderStatus::Pending->value || (int) $order->total_message_id !== $button->totalMessageId || $this->isGiven($order)) {
            return;
        }
        $order->update(['total_agreed_message_id' => $press->id]);
        AuditLog::record(new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.total_agreed', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: null, shopId: (int) $order->shop_id, metadata: ['message_id' => (int) $press->id],
        ));
    }

    /** Whether the customer agreed to the total as it was last told. */
    public function isGiven(Order $order): bool
    {
        if ($order->total_agreed_message_id === null) {
            return false;
        }
        $press = Message::query()->where('tenant_id', $order->tenant_id)->find($order->total_agreed_message_id);

        return TotalButton::pressedIn($press)?->totalMessageId === (int) $order->total_message_id;
    }
}
