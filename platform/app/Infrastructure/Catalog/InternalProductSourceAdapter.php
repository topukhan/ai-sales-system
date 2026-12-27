<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog;

use App\Domain\Catalog\Contracts\ProductSourceAdapter;
use App\Domain\Catalog\DTOs\NormalizedCatalogItem;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use Carbon\CarbonImmutable;

final class InternalProductSourceAdapter implements ProductSourceAdapter
{
    public function fetchProduct(ProductSource $source, string $externalProductId): NormalizedCatalogItem
    {
        $product = Product::query()
            ->where('tenant_id', $source->tenant_id)
            ->where('shop_id', $source->shop_id)
            ->where(function ($query) use ($externalProductId): void {
                $query->where('external_product_id', $externalProductId);
                if (ctype_digit($externalProductId)) {
                    $query->orWhere('id', (int) $externalProductId);
                }
            })
            ->where('is_active', true)
            ->first();

        if ($product === null) {
            throw new ProductSourceUnavailableException('Internal catalog product not found.');
        }

        return $this->toNormalizedItem($product);
    }

    /** @return list<NormalizedCatalogItem> */
    public function fetchCatalog(ProductSource $source): array
    {
        $products = Product::query()
            ->where('tenant_id', $source->tenant_id)
            ->where('shop_id', $source->shop_id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return $products->map(fn (Product $product): NormalizedCatalogItem => $this->toNormalizedItem($product))->values()->all();
    }

    private function toNormalizedItem(Product $product): NormalizedCatalogItem
    {
        $availability = AvailabilityRecord::query()
            ->where('tenant_id', $product->tenant_id)
            ->where('shop_id', $product->shop_id)
            ->where('product_id', $product->id)
            ->whereNull('product_variant_id')
            ->first();

        $status = $availability !== null
            ? (AvailabilityStatus::tryFrom((string) $availability->status) ?? AvailabilityStatus::OutOfStock)
            : AvailabilityStatus::OutOfStock;

        return new NormalizedCatalogItem(
            externalProductId: (string) ($product->external_product_id ?? $product->id),
            name: (string) $product->name,
            price: number_format((float) $product->price, 2, '.', ''),
            isActive: (bool) $product->is_active,
            sourceType: (string) ($availability?->source_type ?? 'status'),
            availabilityStatus: $status,
            stockCount: $availability?->stock_count,
            sourceVersion: $availability?->last_source_version,
            occurredAt: $availability?->last_source_occurred_at ? CarbonImmutable::instance($availability->last_source_occurred_at)->utc() : null,
            sku: $product->sku,
            description: $product->description,
        );
    }
}
