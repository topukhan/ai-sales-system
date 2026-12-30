<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\Handoffs;
use App\Application\Conversations\ServerTexts;
use App\Application\Deliveries\Outbox;
use App\Application\Setup\ShopActor;
use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\TotalButton;
use App\Domain\Tenancy\Models\Shop;

/**
 * What the customer is told after a member acted on an order. It is a person's act: it goes out whoever handles the
 * chat, also with automatic replies off. The caller holds the lock on the conversation.
 */
final class OrderMessages
{
    public function __construct(private readonly Outbox $outbox, private readonly Handoffs $handoffs) {}

    public function approved(Conversation $chat, Order $order, ShopActor $actor): void
    {
        $this->send($chat, $order, $actor, OrderTexts::APPROVED, [], 'order_approved', "order_approved:{$order->id}");
    }

    /** Never with the reason. */
    public function cancelled(Conversation $chat, Order $order, ShopActor $actor): void
    {
        $this->send($chat, $order, $actor, OrderTexts::CANCELLED, [], 'order_cancelled', "order_cancelled:{$order->id}");
    }

    /** Sent again, it follows the one before, so each is told apart. */
    public function total(Conversation $chat, Order $order, ShopActor $actor): Message
    {
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $currency = (string) Shop::query()->where('tenant_id', $chat->tenant_id)->whereKey($chat->shop_id)->value('currency');

        $message = $this->send($chat, $order, $actor, OrderTexts::TOTAL_KNOWN, [
            ':delivery' => OrderTexts::money((string) $order->delivery_charge, $currency, $language),
            ':total' => OrderTexts::money((string) $order->grand_total, $currency, $language),
        ], 'order_total', "order_total:{$order->id}:".(int) $order->total_message_id);
        $this->askToConfirm($chat, $order, $message, $language);

        return $message;
    }

    /** A website cannot prove that a total was read, so the customer is asked to press Confirm under it. */
    private function askToConfirm(Conversation $chat, Order $order, Message $total, CustomerLanguage $language): void
    {
        if ($chat->channel->belongsToMeta()) {
            return;
        }
        $total->update(['metadata' => $total->metadata + ['quick_replies' => [[
            'title' => OrderTexts::get(OrderTexts::BUTTON_CONFIRM, $language),
            'payload' => TotalButton::of((int) $order->id, (int) $total->id)->payload(),
        ]]]]);
    }

    /** @param  array<string, string>  $values */
    private function send(Conversation $chat, Order $order, ShopActor $actor, string $text, array $values, string $kind, string $key): Message
    {
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $this->handoffs->answered($chat);

        return $this->outbox->add($chat, MessageOrigin::Member, OrderTexts::get($text, $language, [':order' => (string) $order->id] + $values), [
            'order_id' => $order->id,
            'client_message_id' => $key,
            // It answers nothing the customer wrote, so a reply that is being prepared still goes out.
            'read_through_message_id' => 0,
            'metadata' => ['kind' => $kind, 'sent_by_user_id' => $actor->userId],
        ]);
    }
}
