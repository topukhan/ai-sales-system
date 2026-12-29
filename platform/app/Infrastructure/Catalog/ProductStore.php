<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog;

use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use Illuminate\Support\Collection;

/** Reads and writes products of one shop, many at once where a file needs it. */
final class ProductStore
{
    private const CHUNK = 500;

    public function find(int $tenantId, int $shopId, int $productId): Product
    {
        return Product::query()->with('availability')->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('id', $productId)->firstOrFail();
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, Product> By code key.
     */
    public function byCodes(int $tenantId, int $shopId, array $keys): array
    {
        $found = [];
        foreach (array_chunk($keys, self::CHUNK) as $chunk) {
            $found += Product::query()->with('availability')->where('tenant_id', $tenantId)->where('shop_id', $shopId)
                ->whereIn('sku_key', $chunk)->get()->keyBy('sku_key')->all();
        }

        return $found;
    }

    /** @return list<int> Sources whose products are changed in the merchant's own system, not here. */
    public function externalSources(int $tenantId, int $shopId): array
    {
        return ProductSource::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->where('authority_mode', AuthorityMode::ExternalApi->value)->pluck('id')->map(intval(...))->all();
    }

    /**
     * Saves the products and then the availability that belongs to each. The caller holds the transaction and the
     * shop's lock.
     *
     * @param  Collection<int, array{product: Product, status: ?string}>  $writes  Status is null when the record stays.
     */
    public function save(Collection $writes): void
    {
        [$new, $old] = $writes->pluck('product')->partition(static fn (Product $product): bool => ! $product->exists);
        $this->insert($new->values());
        $this->update($old->filter(static fn (Product $product): bool => $product->isDirty())->values());
        $this->saveAvailability($writes->filter(static fn (array $write): bool => $write['status'] !== null));
    }

    /** @param  Collection<int, Product>  $products */
    private function insert(Collection $products): void
    {
        // Without a code a new row cannot be found again after inserting many, so those go one by one.
        if ($products->count() < 2 || $products->contains(static fn (Product $product): bool => $product->sku_key === null)) {
            $products->each->save();

            return;
        }

        $now = now();
        foreach ($products->chunk(self::CHUNK) as $chunk) {
            $chunk->each(static fn (Product $product) => $product->forceFill(['created_at' => $now, 'updated_at' => $now]));
            Product::query()->insert($chunk->map->getAttributes()->values()->all());
            $first = $chunk->first();
            $ids = Product::query()->where('tenant_id', $first->tenant_id)->where('shop_id', $first->shop_id)
                ->whereIn('sku_key', $chunk->pluck('sku_key')->all())->pluck('id', 'sku_key');
            $chunk->each(static fn (Product $product) => $product->setAttribute('id', $ids[$product->sku_key]));
        }
    }

    /** @param  Collection<int, Product>  $products */
    private function update(Collection $products): void
    {
        // An upsert answers a taken code by changing the other product, so a changed code is saved alone.
        [$alone, $together] = $products->partition(static fn (Product $product): bool => $products->count() === 1 || $product->isDirty('sku_key'));
        $alone->each->save();

        $now = now();
        foreach ($together->chunk(self::CHUNK) as $chunk) {
            $chunk->each(static fn (Product $product) => $product->forceFill(['updated_at' => $now]));
            Product::query()->upsert($chunk->map->getAttributes()->values()->all(), ['id']);
        }
    }

    /** @param  Collection<int, array{product: Product, status: ?string}>  $writes */
    private function saveAvailability(Collection $writes): void
    {
        $now = now();
        [$existing, $missing] = $writes->partition(static fn (array $write): bool => $write['product']->relationLoaded('availability') && $write['product']->availability !== null);

        foreach ($existing->groupBy('status') as $status => $group) {
            AvailabilityRecord::query()->whereIn('id', $group->map(static fn (array $write): int => (int) $write['product']->availability->id)->all())
                ->update(['status' => $status, 'source_type' => 'status', 'stock_count' => null]);
        }
        foreach ($missing->chunk(self::CHUNK) as $chunk) {
            AvailabilityRecord::query()->insert($chunk->map(static fn (array $write): array => [
                'tenant_id' => $write['product']->tenant_id, 'shop_id' => $write['product']->shop_id, 'product_id' => $write['product']->id,
                'source_type' => 'status', 'status' => $write['status'], 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
    }
}
