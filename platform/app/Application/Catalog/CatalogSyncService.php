<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Contracts\ProductSourceResolver;
use App\Domain\Catalog\DTOs\NormalizedCatalogItem;
use App\Domain\Catalog\DTOs\SyncOutcome;
use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ExternalAuthorityViolationException;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Catalog\Services\StaleEventGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CatalogSyncService
{
    public function __construct(
        private readonly StaleEventGuard $staleEventGuard,
        private readonly ProductSourceResolver $adapterResolver,
    ) {}

    public function applyExternalUpdate(int $tenantId, int $shopId, ProductSource $source, NormalizedCatalogItem $item): SyncOutcome
    {
        if ((int) $source->tenant_id !== $tenantId || (int) $source->shop_id !== $shopId) {
            throw new ExternalAuthorityViolationException('ProductSource does not belong to active tenant/shop.', 404);
        }

        if ($source->status !== 'active') {
            throw new ExternalAuthorityViolationException('External sync rejected: product source is inactive.', 409);
        }

        if ($source->authority_mode !== AuthorityMode::ExternalApi->value) {
            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => 'system',
                'event' => 'sync.rejected_internal_mode',
                'subject_type' => 'product_source',
                'subject_id' => $source->id,
                'metadata' => ['external_product_id' => $item->externalProductId],
            ]);
            throw new ExternalAuthorityViolationException('External sync rejected: shop authority mode is internal.', 409);
        }

        return DB::transaction(function () use ($tenantId, $shopId, $source, $item): SyncOutcome {
            $product = Product::query()
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->where('product_source_id', $source->id)
                ->where('external_product_id', $item->externalProductId)
                ->lockForUpdate()
                ->first();

            $availability = $product !== null
                ? AvailabilityRecord::query()
                    ->where('tenant_id', $tenantId)
                    ->where('shop_id', $shopId)
                    ->where('product_id', $product->id)
                    ->whereNull('product_variant_id')
                    ->lockForUpdate()
                    ->first()
                : null;

            $lastVersion = $availability?->last_source_version;
            $lastOccurredAt = $availability?->last_source_occurred_at !== null
                ? CarbonImmutable::instance($availability->last_source_occurred_at)->utc()
                : null;

            if ($product !== null && $this->staleEventGuard->isStale($item->sourceVersion, $item->occurredAt, $lastVersion, $lastOccurredAt)) {
                AuditLog::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'actor_type' => 'system',
                    'event' => 'sync.stale_ignored',
                    'subject_type' => 'product',
                    'subject_id' => $product->id,
                    'metadata' => [
                        'external_product_id' => $item->externalProductId,
                        'incoming_version' => $item->sourceVersion,
                        'last_source_version' => $lastVersion,
                    ],
                ]);

                return SyncOutcome::ignoredStale((int) $product->id, 'stale_event');
            }

            if ($product === null) {
                $product = Product::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'product_source_id' => $source->id,
                    'external_product_id' => $item->externalProductId,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'description' => $item->description,
                    'price' => $item->price,
                    'is_active' => $item->isActive,
                ]);
            } else {
                $product->update([
                    'sku' => $item->sku ?? $product->sku,
                    'name' => $item->name,
                    'description' => $item->description ?? $product->description,
                    'price' => $item->price,
                    'is_active' => $item->isActive,
                ]);
            }

            $availAttrs = [
                'source_type' => $item->sourceType,
                'status' => $item->availabilityStatus->value,
                'stock_count' => $item->stockCount,
                'last_source_version' => $item->sourceVersion ?? $lastVersion,
                'last_source_occurred_at' => $item->occurredAt ?? $lastOccurredAt,
                'synced_at' => now(),
            ];

            if ($availability === null) {
                AvailabilityRecord::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'product_id' => $product->id,
                    'product_variant_id' => null,
                    ...$availAttrs,
                ]);
            } else {
                $availability->update($availAttrs);
            }

            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => 'system',
                'event' => 'sync.applied',
                'subject_type' => 'product',
                'subject_id' => $product->id,
                'metadata' => [
                    'external_product_id' => $item->externalProductId,
                    'source_version' => $item->sourceVersion,
                ],
            ]);

            return SyncOutcome::applied((int) $product->id);
        });
    }

    public function pullFromExternalSource(int $tenantId, int $shopId, ProductSource $source, string $externalProductId): SyncOutcome
    {
        if ((int) $source->tenant_id !== $tenantId || (int) $source->shop_id !== $shopId) {
            throw new ExternalAuthorityViolationException('ProductSource does not belong to active tenant/shop.', 404);
        }

        if ($source->status !== 'active') {
            throw new ExternalAuthorityViolationException('Pull rejected: product source is inactive.', 409);
        }

        if ($source->authority_mode !== AuthorityMode::ExternalApi->value) {
            throw new ExternalAuthorityViolationException('Pull rejected: shop authority mode is internal.', 409);
        }

        $adapter = $this->adapterResolver->resolve($source);
        $item = $adapter->fetchProduct($source, $externalProductId);

        return $this->applyExternalUpdate($tenantId, $shopId, $source, $item);
    }

    public function updateManualAvailability(int $tenantId, int $shopId, Product $product, AvailabilityStatus $status, ?string $price = null): Product
    {
        if ((int) $product->tenant_id !== $tenantId || (int) $product->shop_id !== $shopId) {
            throw new ExternalAuthorityViolationException('Product does not belong to active tenant/shop.', 404);
        }

        if ($product->product_source_id !== null) {
            $source = ProductSource::query()
                ->where('id', $product->product_source_id)
                ->where('tenant_id', $tenantId)
                ->first();

            if ($source !== null && $source->authority_mode === AuthorityMode::ExternalApi->value) {
                throw new ExternalAuthorityViolationException('Manual overwrite rejected: external merchant system is authoritative (D1/P06).', 422);
            }
        }

        return DB::transaction(function () use ($tenantId, $shopId, $product, $status, $price): Product {
            if ($price !== null) {
                $product->update(['price' => $price]);
            }

            // Internal manual status NEVER fabricates exact inventory counts (stock_count = null).
            AvailabilityRecord::query()->updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'product_id' => $product->id,
                    'product_variant_id' => null,
                ],
                [
                    'source_type' => 'status',
                    'status' => $status->value,
                    'stock_count' => null,
                ],
            );

            return $product->fresh(['availabilityRecords']);
        });
    }
}
