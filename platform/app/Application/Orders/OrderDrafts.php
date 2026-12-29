<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Setup\ShopActor;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\Services\PhoneNormalizer;

/** Reads and changes the draft of a chat. A field that is not given stays as it is. */
final class OrderDrafts
{
    /** So that a quote fits into one message of Messenger. More go to a person. */
    public const MOST_PRODUCTS = 10;

    public function __construct(
        private readonly OrderLock $lock,
        private readonly PhoneNormalizer $phones,
        private readonly ReplaceableOrders $replaceable,
    ) {}

    public function of(Conversation $chat): OrderDraft
    {
        $owner = ['tenant_id' => (int) $chat->tenant_id, 'shop_id' => (int) $chat->shop_id, 'conversation_id' => (int) $chat->id];

        return OrderDraft::query()->firstOrNew($owner, ['version' => 0]);
    }

    /** @param  array<string, mixed>  $fields  Validated. */
    public function save(ShopActor $actor, int $conversationId, array $fields): OrderDraft
    {
        return $this->lock->forMember($actor, $conversationId, function (Conversation $chat) use ($fields): OrderDraft {
            if ($fields['drop_change'] ?? false) {
                $this->replaceable->drop($chat);
            }
            // A person who saves the order after a change could not happen makes it an order of its own.
            $this->replaceable->forgetImpossible($chat);

            return $this->change($chat, $fields);
        });
    }

    /**
     * Loads a pending order, to replace it. Loaded once, what the customer changed since stays. The caller holds the
     * locks and has checked that the order can be replaced.
     */
    public function replace(Conversation $chat, Order $order): OrderDraft
    {
        $draft = $this->of($chat);
        if ($draft->replaces_order_id === (int) $order->id) {
            return $draft;
        }
        $quoted = (array) OrderQuote::query()->where('tenant_id', $order->tenant_id)->whereKey($order->quote_id)->first()?->facts;
        $zone = DeliveryZone::query()->where('tenant_id', $order->tenant_id)->where('shop_id', $order->shop_id)
            ->where('is_active', true)->find($quoted['delivery_zone_id'] ?? null);
        $items = $order->items()->whereNotNull('product_id')->orderBy('id')->get()
            ->map(static fn (OrderItem $item): array => ['product_id' => (int) $item->product_id, 'quantity' => (int) $item->quantity])->all();
        $draft->fill([
            'items' => $items === [] ? null : $items, 'customer_name' => $order->customer_name,
            'normalized_phone' => $order->normalized_phone, 'delivery_address' => $order->delivery_address,
            'area' => $quoted['area'] ?? null, 'delivery_zone_id' => $zone?->id, 'payment_method' => $order->payment_method,
            'replaces_order_id' => (int) $order->id, 'version' => $draft->version + 1,
        ])->save();

        return $draft;
    }

    /**
     * The same values again change nothing. The caller holds the lock on the conversation.
     *
     * @param  array<string, mixed>  $fields  items, customer_name, phone, delivery_address, area, delivery_zone_id, payment_method
     */
    public function change(Conversation $chat, array $fields): OrderDraft
    {
        $draft = $this->of($chat);
        $values = $this->values($chat, $fields);
        // The database may give the keys of an item back in another order, which must not count as a change.
        if (array_key_exists('items', $values) && $values['items'] == $draft->items) {
            unset($values['items']);
        }
        $draft->fill($values);
        if ($draft->isDirty(array_keys($values))) {
            $draft->version++;
            $draft->save();
        }

        return $draft;
    }

    /**
     * Takes out what cannot be ordered any more: a product that is gone, switched off or without a price. The caller
     * holds the lock on the conversation.
     *
     * @return list<int> Those without a price, so that the team can be asked.
     */
    public function dropUnorderable(Conversation $chat): array
    {
        $items = $this->of($chat)->items ?? [];
        $prices = Product::query()->where('tenant_id', $chat->tenant_id)->where('shop_id', $chat->shop_id)->where('is_active', true)
            ->whereKey(array_column($items, 'product_id'))->pluck('price', 'id');
        $unpriced = $prices->filter(static fn (mixed $price): bool => bccomp((string) $price, '0', 2) === 0)->keys()->map(intval(...))->all();
        $kept = array_values(array_filter($items, static fn (array $item): bool => $prices->has($item['product_id']) && ! in_array((int) $item['product_id'], $unpriced, true)));
        if (count($kept) !== count($items)) {
            $this->change($chat, ['items' => $kept]);
        }

        return $unpriced;
    }

    /** After an order: the items are done with, name, phone and address stay for the next one. */
    public function clear(OrderDraft $draft): void
    {
        $draft->emptied();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function values(Conversation $chat, array $fields): array
    {
        $values = array_intersect_key($fields, array_flip(['customer_name', 'delivery_address', 'area', 'delivery_zone_id', 'payment_method']));
        $values = array_map(static fn (mixed $value): mixed => is_string($value) && trim($value) === '' ? null : $value, $values);
        if (array_key_exists('phone', $fields)) {
            $phone = trim((string) $fields['phone']);
            $values['normalized_phone'] = $phone === '' ? null : $this->phones->normalize($phone);
        }
        if (isset($values['delivery_zone_id'])) {
            $this->refuseUnknownZone($chat, (int) $values['delivery_zone_id']);
        }
        if (array_key_exists('items', $fields)) {
            $values['items'] = $this->items($chat, (array) $fields['items']);
        }

        return $values;
    }

    /**
     * @param  array<int, array{product_id: int|string, quantity: int|string}>  $items
     * @return ?list<array{product_id: int, quantity: int}>
     */
    private function items(Conversation $chat, array $items): ?array
    {
        $quantities = [];
        foreach ($items as $item) {
            $id = (int) $item['product_id'];
            $quantities[$id] = ($quantities[$id] ?? 0) + (int) $item['quantity'];
        }
        if (count($quantities) > self::MOST_PRODUCTS) {
            throw new OrderDomainException('An order holds at most '.self::MOST_PRODUCTS.' different products.');
        }

        $products = Product::query()->where('tenant_id', $chat->tenant_id)->where('shop_id', $chat->shop_id)
            ->where('is_active', true)->whereKey(array_keys($quantities))->get()->keyBy('id');
        $lines = [];
        foreach ($quantities as $id => $quantity) {
            $product = $products->get($id) ?? throw new OrderDomainException('Product is unavailable in this shop.');
            if (bccomp((string) $product->price, '0', 2) === 0) {
                throw new OrderDomainException("Product [{$product->name}] has no price yet, so it cannot be ordered. Enter its price first.");
            }
            $lines[] = ['product_id' => $id, 'quantity' => $quantity];
        }

        return $lines === [] ? null : $lines;
    }

    private function refuseUnknownZone(Conversation $chat, int $zoneId): void
    {
        $exists = DeliveryZone::query()->where('tenant_id', $chat->tenant_id)->where('shop_id', $chat->shop_id)
            ->where('is_active', true)->whereKey($zoneId)->exists();
        if (! $exists) {
            throw new OrderDomainException('Delivery zone is unavailable for this shop.');
        }
    }
}
