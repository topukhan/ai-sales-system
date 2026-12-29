<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Tenancy\Models\ShopPolicy;

/**
 * What a draft costs today, from the catalog, the delivery areas and the settings. Call it under the shared lock on
 * the shop, or a price could change while it is read.
 */
final class QuotePricing
{
    /** A missing part of a draft, in the words a member reads. */
    private const MISSING_WORDS = [
        'items' => 'a product', 'customer_name' => 'customer name', 'phone' => 'phone number', 'delivery_address' => 'delivery address',
    ];

    public function __construct(
        private readonly AuthoritativeCatalogQueryService $catalog,
        private readonly OrderAmounts $amounts,
    ) {}

    /**
     * @return array<string, mixed> Everything a quote is a copy of. Two equal results are the same offer.
     *
     * @throws OrderDomainException When something is missing or cannot be ordered.
     */
    public function facts(OrderDraft $draft): array
    {
        if ($draft->missing() !== []) {
            $words = array_map(static fn (string $field): string => self::MISSING_WORDS[$field], $draft->missing());
            throw new OrderDomainException('Missing for a quote: '.implode(', ', $words).'.');
        }
        $shop = ['tenant_id' => (int) $draft->tenant_id, 'shop_id' => (int) $draft->shop_id];
        $lines = array_map(fn (array $item): array => $this->line($shop, (int) $item['product_id'], (int) $item['quantity']), (array) $draft->items);
        $policy = ShopPolicy::query()->where($shop)->first();
        // An area that is gone or switched off is like an unknown one: its charge is not set.
        $zone = $draft->delivery_zone_id === null ? null
            : DeliveryZone::query()->where($shop)->where('is_active', true)->find($draft->delivery_zone_id);
        $method = $draft->payment_method ?? ($policy?->cod_enabled === false ? 'prepaid' : 'cod');

        return [
            'items' => $lines,
            ...$this->amounts->calculate($lines, $policy, $zone, $method),
            'payment_method' => $method,
            'delivery_zone_id' => $zone?->id,
            'delivery_zone_name' => $zone?->name,
            'area' => $draft->area,
            'customer_name' => $draft->customer_name,
            'phone' => $draft->normalized_phone,
            'delivery_address' => $draft->delivery_address,
            'replaces_order_id' => $draft->replaces_order_id,
        ];
    }

    /**
     * @param  array{tenant_id: int, shop_id: int}  $shop
     * @return array{product_id: int, name: string, unit_price: string, quantity: int, line_total: string}
     */
    private function line(array $shop, int $productId, int $quantity): array
    {
        try {
            $item = $this->catalog->getAuthoritativeProduct($shop['tenant_id'], $shop['shop_id'], $productId);
        } catch (ProductSourceUnavailableException) {
            throw new OrderDomainException('Authoritative merchant catalog unavailable; order cannot be created.', 503);
        }
        if ($item === null) {
            throw new OrderDomainException('Product is unavailable in this shop.');
        }
        if (bccomp($item->price, '0', 2) === 0) {
            throw new OrderDomainException("Product [{$item->name}] has no price yet, so it cannot be ordered. Enter its price first.");
        }
        if ($item->availabilityStatus === AvailabilityStatus::OutOfStock) {
            throw new OrderDomainException("Product [{$item->name}] is out of stock.");
        }
        if ($item->sourceType === 'count' && $item->stockCount !== null && $item->stockCount < $quantity) {
            throw new OrderDomainException("Requested quantity for [{$item->name}] exceeds available stock.");
        }

        return [
            'product_id' => $productId, 'name' => $item->name, 'unit_price' => $item->price,
            'quantity' => $quantity, 'line_total' => bcmul($item->price, (string) $quantity, 2),
        ];
    }
}
