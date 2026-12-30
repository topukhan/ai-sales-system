<?php

declare(strict_types=1);

namespace App\Application\Ai\Prompt;

use App\Application\Orders\DraftStages;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\DraftStage;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;

/** The order the customer is putting together, so that the model knows what is there and what is missing. */
final class OrderFacts
{
    /** How many orders of a chat the model is told about. */
    private const ORDERS = 5;

    private const STATES = ['pending' => 'not approved yet', 'confirmed' => 'approved', 'cancelled' => 'cancelled'];

    public function __construct(private readonly DraftStages $stages) {}

    /** @return array<string, mixed> Empty while nothing was ordered in this chat. */
    public function for(int $tenantId, int $shopId, int $conversationId): array
    {
        return $this->placed($tenantId, $conversationId) + $this->draft($tenantId, $shopId, $conversationId);
    }

    /** @return array<string, mixed> So that the model can name the order to change or cancel. */
    private function placed(int $tenantId, int $conversationId): array
    {
        $orders = Order::query()->where('tenant_id', $tenantId)->where('conversation_id', $conversationId)
            ->orderByDesc('id')->limit(self::ORDERS)->get();
        if ($orders->isEmpty()) {
            return [];
        }
        $answered = (int) Conversation::query()->where('tenant_id', $tenantId)->whereKey($conversationId)->value('answered_through_message_id');
        $asked = $orders->first(static fn (Order $order): bool => $order->status === 'pending' && $order->cancel_requested_message_id === $answered);

        return ['orders_of_this_chat' => $orders->map(static fn (Order $order): array => [
            'order_id' => (int) $order->id, 'state' => self::STATES[$order->status],
        ])->all()] + ($asked === null ? [] : ['cancel_question_waiting_for_a_yes' => (int) $asked->id]);
    }

    /** @return array<string, mixed> */
    private function draft(int $tenantId, int $shopId, int $conversationId): array
    {
        $chat = ['tenant_id' => $tenantId, 'conversation_id' => $conversationId];
        $draft = OrderDraft::query()->where($chat)->first();
        if ($draft === null) {
            return [];
        }
        $quantities = array_column($draft->items ?? [], 'quantity', 'product_id');
        $names = Product::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->whereKey(array_keys($quantities))->pluck('name', 'id');
        $items = array_map(static fn (int $id, int $quantity): array => ['product_id' => $id, 'name' => (string) $names->get($id), 'quantity' => $quantity], array_keys($quantities), $quantities);
        $stage = $this->stages->of($draft);

        return [
            'order_so_far' => array_filter([
                'items' => $items,
                'name' => $draft->customer_name,
                // As the customer writes it, so that the model may repeat it.
                'phone' => $draft->normalized_phone === null ? null : preg_replace('/^\+88(?=01)/', '', $draft->normalized_phone),
                'address' => $draft->delivery_address,
                'area' => $draft->area,
                'payment_method' => $draft->payment_method,
            ], static fn (mixed $value): bool => $value !== null && $value !== []),
            'order_stage' => $stage->value,
        ] + ($stage === DraftStage::Collecting ? ['still_missing' => $draft->missing()] : []) + [
            'summary_waiting_for_a_yes' => $stage === DraftStage::AwaitingYes ? 'yes' : 'no',
        ];
    }
}
