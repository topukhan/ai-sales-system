<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Application\Setup\MoneyAmount;
use App\Application\Setup\SetupChange;
use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ExternalAuthorityViolationException;
use App\Domain\Catalog\Models\Product;
use App\Domain\Tenancy\Enums\Permission;
use App\Infrastructure\Catalog\ProductStore;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * The one place where the merchant's side writes products: form, API and file. A product always gets its
 * availability record with it, because without one the AI and orders cannot see it.
 *
 * Fields: sku, name, description, price, is_active, availability. Those left out stay as they are.
 */
final class ProductWriter
{
    private const AUDITED = ['name' => 'name', 'sku' => 'code', 'description' => 'description', 'price' => 'price', 'is_active' => 'active'];

    public function __construct(private readonly SetupChange $change, private readonly ProductStore $store) {}

    /** @param  array<string, mixed>  $fields */
    public function create(ShopActor $actor, array $fields): Product
    {
        return $this->inCatalog($actor, function () use ($actor, $fields): Product {
            $product = $this->blank($actor);
            $this->saveAll($actor, [[$product, $fields]]);

            return $this->store->find($actor->tenantId, (int) $actor->shopId, (int) $product->id);
        });
    }

    /** @param  array<string, mixed>  $fields */
    public function update(ShopActor $actor, int $productId, array $fields): Product
    {
        return $this->inCatalog($actor, function () use ($actor, $productId, $fields): Product {
            $product = $this->store->find($actor->tenantId, (int) $actor->shopId, $productId);
            if (in_array((int) $product->product_source_id, $this->store->externalSources($actor->tenantId, (int) $actor->shopId), true)) {
                throw new ExternalAuthorityViolationException('Manual overwrite rejected: external merchant system is authoritative (D1/P06).', 422);
            }
            $this->saveAll($actor, [[$product, $fields]]);

            return $this->store->find($actor->tenantId, (int) $actor->shopId, $productId);
        });
    }

    /**
     * Runs work that changes the catalog: one at a time for each shop, with the person's rights read again.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function inCatalog(ShopActor $actor, Closure $work): mixed
    {
        try {
            return $this->change->run($actor, Permission::ManageCatalog, static fn (): mixed => $work());
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'uq_prod_code')) {
                throw $e;
            }

            throw ValidationException::withMessages(['sku' => 'Another product of this shop already has this code.']);
        }
    }

    public function blank(ShopActor $actor): Product
    {
        // Every column is named, so that many new rows can be inserted in one statement.
        return new Product([
            'tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId, 'sku' => null, 'description' => null, 'is_active' => true,
        ]);
    }

    /**
     * Only inside inCatalog(). Existing products come with their availability loaded.
     *
     * @param  list<array{Product, array<string, mixed>}>  $changes
     * @param  array<string, mixed>  $metadata  More for each audit row.
     */
    public function saveAll(ShopActor $actor, array $changes, array $metadata = []): void
    {
        $writes = collect($changes)->map(fn (array $change): ?array => $this->prepare(...$change))->filter()->values();
        $events = $writes->map(static fn (array $write): string => $write['product']->exists ? 'product.updated' : 'product.created');

        $this->store->save($writes);

        foreach ($writes->chunk(500) as $chunk) {
            AuditLog::recordMany($chunk->map(static fn (array $write, int $at): AuditEntry => new AuditEntry(
                tenantId: $actor->tenantId,
                event: $events[$at],
                subjectType: 'product',
                subjectId: (int) $write['product']->id,
                actorUserId: $actor->userId,
                shopId: $actor->shopId,
                metadata: ['changed_fields' => $write['changed']] + $metadata,
            ))->values()->all());
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return ?array{product: Product, status: ?string, changed: list<string>} Null when nothing changes.
     */
    private function prepare(Product $product, array $fields): ?array
    {
        if (array_key_exists('price', $fields)) {
            $fields['price'] = MoneyAmount::normalise($fields['price']);
        }
        $product->fill(array_intersect_key($fields, self::AUDITED));
        $product->deriveColumns();

        $record = $product->exists ? $product->availability : null;
        $wanted = isset($fields['availability']) ? AvailabilityStatus::from($fields['availability'])->value : null;
        $status = match (true) {
            $record === null => $wanted ?? AvailabilityStatus::InStock->value,
            $wanted !== null && $wanted !== $record->status => $wanted,
            default => null,
        };

        $dirty = $product->exists ? $product->getDirty() : array_filter($product->getAttributes(), static fn (mixed $value): bool => $value !== null);
        $changed = array_values(array_intersect_key(self::AUDITED, $dirty));
        if ($status !== null) {
            $changed[] = 'availability';
        }

        return $changed === [] ? null : ['product' => $product, 'status' => $status, 'changed' => $changed];
    }
}
