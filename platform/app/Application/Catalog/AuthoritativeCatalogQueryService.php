<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Domain\Catalog\DTOs\NormalizedCatalogItem;
use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use Carbon\CarbonImmutable;

final class AuthoritativeCatalogQueryService
{
    public function __construct(private readonly CatalogSyncService $syncService) {}

    /**
     * Authoritative read seam for AI & Order layers:
     * - Strictly scoped to (tenantId, shopId); returns null on unknown/inactive/cross-tenant items (zero invention).
     * - For external_api items whose cache is missing or older than $maxAgeSeconds, refreshes live via secure API
     *   and fails closed (throws ProductSourceUnavailableException) if external API is unreachable.
     */
    public function getAuthoritativeProduct(int $tenantId, int $shopId, int $productId, int $maxAgeSeconds = 300): ?NormalizedCatalogItem
    {
        $product = Product::query()
            ->where('id', $productId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('is_active', true)
            ->first();

        if ($product === null) {
            return null;
        }

        $availability = AvailabilityRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('product_id', $product->id)
            ->whereNull('product_variant_id')
            ->first();

        if ($product->product_source_id !== null) {
            $source = ProductSource::query()
                ->where('id', $product->product_source_id)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->first();

            if ($source !== null && $source->authority_mode === AuthorityMode::ExternalApi->value) {
                $isExpired = $availability === null
                    || $availability->synced_at === null
                    || $availability->synced_at->lt(now()->subSeconds($maxAgeSeconds));

                if ($isExpired) {
                    if ($source->status !== 'active') {
                        throw new ProductSourceUnavailableException('External merchant source is inactive.');
                    }
                    if ($product->external_product_id === null) {
                        throw new ProductSourceUnavailableException('External product mapping missing external_product_id.');
                    }

                    $this->syncService->pullFromExternalSource($tenantId, $shopId, $source, (string) $product->external_product_id);
                    $product->refresh();
                    if (! $product->is_active) {
                        return null;
                    }
                    $availability = AvailabilityRecord::query()
                        ->where('tenant_id', $tenantId)
                        ->where('shop_id', $shopId)
                        ->where('product_id', $product->id)
                        ->whereNull('product_variant_id')
                        ->first();
                }
            }
        }

        if ($availability === null) {
            return null;
        }

        $status = AvailabilityStatus::tryFrom((string) $availability->status);
        if ($status === null) {
            return null;
        }

        return new NormalizedCatalogItem(
            externalProductId: (string) ($product->external_product_id ?? $product->id),
            name: (string) $product->name,
            price: number_format((float) $product->price, 2, '.', ''),
            isActive: (bool) $product->is_active,
            sourceType: (string) $availability->source_type,
            availabilityStatus: $status,
            stockCount: $availability->stock_count,
            sourceVersion: $availability->last_source_version,
            occurredAt: $availability->last_source_occurred_at !== null
                ? CarbonImmutable::instance($availability->last_source_occurred_at)->utc()
                : null,
            sku: $product->sku,
            description: $product->description,
        );
    }
}
