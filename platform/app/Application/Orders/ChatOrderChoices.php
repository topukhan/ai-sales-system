<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;

/** What the order form of a chat needs beside the draft: names for its products, the areas, the orders of the chat. */
final class ChatOrderChoices
{
    /** @return array<string, mixed> */
    public function of(Conversation $chat, OrderDraft $draft): array
    {
        $shop = ['tenant_id' => (int) $chat->tenant_id, 'shop_id' => (int) $chat->shop_id];

        return [
            'products' => Product::query()->where($shop)->whereKey(array_column($draft->items ?? [], 'product_id'))->get(['id', 'name', 'price']),
            'zones' => DeliveryZone::query()->where($shop)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'charge']),
            'orders' => Order::query()->where($shop)->where('conversation_id', $chat->id)->orderByDesc('id')->limit(10)
                ->get(['id', 'status', 'grand_total']),
        ];
    }
}
