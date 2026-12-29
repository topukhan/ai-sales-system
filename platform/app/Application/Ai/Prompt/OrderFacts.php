<?php

declare(strict_types=1);

namespace App\Application\Ai\Prompt;

use App\Domain\Catalog\Models\Product;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderQuote;

/** The order the customer is putting together, so that the model knows what is there and what is missing. */
final class OrderFacts
{
    /** @return array<string, mixed> Empty while nothing was ordered in this chat. */
    public function for(int $tenantId, int $shopId, int $conversationId): array
    {
        $chat = ['tenant_id' => $tenantId, 'conversation_id' => $conversationId];
        $draft = OrderDraft::query()->where($chat)->first();
        if ($draft === null) {
            return [];
        }
        $quantities = array_column($draft->items ?? [], 'quantity', 'product_id');
        $names = Product::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->whereKey(array_keys($quantities))->pluck('name', 'id');
        $items = array_map(static fn (int $id, int $quantity): array => ['product_id' => $id, 'name' => (string) $names->get($id), 'quantity' => $quantity], array_keys($quantities), $quantities);
        $quote = OrderQuote::query()->where($chat)->orderByDesc('id')->first();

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
            'summary_waiting_for_a_yes' => $quote?->result === OrderQuote::OPEN && $quote->draft_version === $draft->version ? 'yes' : 'no',
        ];
    }
}
