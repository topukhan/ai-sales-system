<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\Handoffs;
use App\Application\Conversations\ServerTexts;
use App\Application\Deliveries\Outbox;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\CustomerYes;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderQuote;

/**
 * Writes an order with its evidence, its record and its message. Only OrderAcceptance calls it, after its checks and
 * under its locks.
 */
final class OrderCreation
{
    public function __construct(
        private readonly OrderDrafts $drafts,
        private readonly OrderCustomers $customers,
        private readonly Outbox $outbox,
        private readonly Handoffs $handoffs,
        private readonly ReplaceableOrders $orders,
        private readonly PaymentClaims $claims,
    ) {}

    /** @param  ?Order  $replaced  Locked, and found replaceable. It is cancelled together with the new order. */
    public function create(Conversation $chat, OrderDraft $draft, OrderQuote $quote, CustomerYes $yes, ?Order $replaced = null): Order
    {
        $facts = $quote->facts;
        $customerId = $this->customers->for($chat, $facts['phone'], $facts['customer_name']);
        $duplicate = $this->customers->isPhoneOfAnother((int) $chat->tenant_id, $facts['phone'], $customerId);
        $copied = array_flip([
            'subtotal', 'discount', 'delivery_charge', 'cod_fee', 'grand_total', 'advance_paid', 'due_amount', 'cod_collectible',
            'payment_status', 'payment_method', 'advance_rule', 'advance_amount', 'delivery_zone_name', 'customer_name', 'delivery_address',
        ]);
        $order = Order::query()->create(array_intersect_key($facts, $copied) + [
            'tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id,
            'customer_id' => $customerId, 'quote_id' => $quote->id, 'idempotency_key' => "quote:{$quote->id}",
            'replaces_order_id' => $replaced?->id,
            'status' => OrderStatus::Pending->value, 'normalized_phone' => $facts['phone'], 'duplicate_phone_warning' => $duplicate,
            'customer_yes_source' => $yes->source, 'customer_yes_message_id' => $yes->messageId,
            'customer_yes_note' => $yes->note, 'customer_yes_member_id' => $yes->memberId, 'customer_confirmed_at' => now(),
        ]);
        foreach ($facts['items'] as $line) {
            OrderItem::query()->create([
                'tenant_id' => $chat->tenant_id, 'order_id' => $order->id, 'product_id' => $line['product_id'],
                'product_name_snapshot' => $line['name'], 'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'], 'line_total' => $line['line_total'],
            ]);
        }
        if ($replaced !== null) {
            $this->orders->cancel($replaced, ReplaceableOrders::REPLACED, $yes->memberId);
        }
        $this->claims->attachTo($chat, $order);
        $quote->close(OrderQuote::ACCEPTED);
        $this->drafts->clear($draft);
        $this->record($order, $yes);
        $this->tell($chat, $order, $yes);

        return $order;
    }

    /** "Order received" is saved with the order, so it exists whenever the order does, and only once. */
    private function tell(Conversation $chat, Order $order, CustomerYes $yes): void
    {
        if ($yes->isByMember()) {
            $this->handoffs->answered($chat);
        }
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        // A member's own act goes out also with automatic replies off. It answers nothing the customer wrote.
        [$origin, $columns, $metadata] = $yes->isByMember()
            ? [MessageOrigin::Member, ['read_through_message_id' => 0], ['sent_by_user_id' => $yes->memberId]]
            : [MessageOrigin::System, [], []];
        $this->outbox->add($chat, $origin, OrderTexts::get(OrderTexts::ORDER_RECEIVED, $language, [':order' => (string) $order->id]), $columns + [
            'order_id' => $order->id,
            'client_message_id' => "order_received:{$order->id}",
            'metadata' => ['kind' => 'order_received'] + $metadata,
        ]);
    }

    private function record(Order $order, CustomerYes $yes): void
    {
        $events = ['order.created' => [
            'grand_total' => $order->grand_total, 'payment_status' => $order->payment_status,
            'customer_yes' => $yes->source, 'duplicate_phone_warning' => $order->duplicate_phone_warning,
        ]];
        if ($order->duplicate_phone_warning) {
            $events['order.duplicate_phone_warning'] = ['conversation_id' => (int) $order->conversation_id];
        }
        foreach ($events as $event => $metadata) {
            AuditLog::record(new AuditEntry(
                tenantId: (int) $order->tenant_id, event: $event, subjectType: 'order', subjectId: (int) $order->id,
                actorUserId: $yes->memberId, shopId: (int) $order->shop_id, metadata: $metadata,
            ));
        }
    }
}
