<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a customer wants to order, one row for each chat, used again for the next order. Its version rises with every
 * change and never goes back. It holds product IDs and quantities, never prices.
 *
 * @property ?list<array{product_id: int, quantity: int}> $items
 */
class OrderDraft extends Model
{
    protected $table = 'order_drafts';

    protected $fillable = [
        'tenant_id', 'shop_id', 'conversation_id', 'version', 'items', 'customer_name', 'normalized_phone',
        'delivery_address', 'area', 'delivery_zone_id', 'payment_method', 'replaces_order_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['items' => 'array', 'version' => 'integer', 'delivery_zone_id' => 'integer', 'replaces_order_id' => 'integer'];
    }

    /** The items are done with, or taken out again. Name, phone and address stay. */
    public function emptied(): void
    {
        $this->update(['items' => null, 'payment_method' => null, 'replaces_order_id' => null, 'version' => $this->version + 1]);
    }

    /** @return list<string> What a quote cannot do without. */
    public function missing(): array
    {
        $needed = [
            'items' => $this->items, 'customer_name' => $this->customer_name,
            'phone' => $this->normalized_phone, 'delivery_address' => $this->delivery_address,
        ];

        return array_keys(array_filter($needed, static fn (mixed $value): bool => $value === null || $value === '' || $value === []));
    }
}
