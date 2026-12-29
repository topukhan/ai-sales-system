<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Application\Setup\ShopActor;
use App\Domain\Catalog\Import\ColumnGuess;
use App\Domain\Catalog\Import\CsvFile;
use App\Domain\Catalog\Import\CsvRejected;
use App\Domain\Catalog\Import\ImportPlan;
use App\Domain\Catalog\Import\RowReader;
use App\Domain\Catalog\Models\CatalogImport;
use App\Domain\Catalog\Models\Product;
use App\Infrastructure\Catalog\ProductStore;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A product file in three steps: upload, preview, save. An upload belongs to one person in one shop. */
final class CatalogImports
{
    public function __construct(private readonly ProductWriter $writer, private readonly ProductStore $store) {}

    /** @return array{id: int, headers: list<string>, columns: array<string, ?int>, rows: int} */
    public function upload(ShopActor $actor, string $bytes): array
    {
        try {
            $file = CsvFile::read($bytes);
        } catch (CsvRejected $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $import = $this->writer->inCatalog($actor, static fn (): CatalogImport => CatalogImport::query()->create([
            'tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId, 'user_id' => $actor->userId,
            'headers' => $file['headers'], 'rows' => $file['rows'],
        ]));

        return ['id' => (int) $import->id, 'headers' => $file['headers'], 'columns' => ColumnGuess::from($file['headers']), 'rows' => count($file['rows'])];
    }

    /**
     * @param  array<string, ?int>  $columns
     * @return array{revision: string, new: list<array<string, mixed>>, changed: list<array<string, mixed>>, unchanged: int, bad: list<array<string, mixed>>}
     */
    public function preview(ShopActor $actor, int $importId, array $columns): array
    {
        return $this->writer->inCatalog($actor, function () use ($actor, $importId, $columns): array {
            $import = $this->find($actor, $importId);
            if ($import->result !== null) {
                throw ValidationException::withMessages(['columns' => 'This file is saved already. Upload it again to make more changes.']);
            }
            $this->assertFits($columns, count($import->headers));
            [$plan] = $this->plan($actor, $import->rows, $columns);
            $import->update(['columns' => $columns, 'plan' => $plan, 'revision' => (string) Str::uuid()]);
            $of = static fn (string $kind): array => array_values(array_map(
                // A new product shows what it gets when the file does not say, so that nothing is a surprise.
                static fn (array $row): array => [
                    'line' => $row['line'], 'sku' => $row['sku'], 'name' => $row['name'], 'changes' => $row['changes'], 'reason' => $row['reason'],
                    'values' => $row['fields'] + ($row['kind'] === 'new' ? ['availability' => 'in_stock', 'is_active' => true] : []),
                ],
                array_filter($plan, static fn (array $row): bool => $row['kind'] === $kind),
            ));

            return ['revision' => $import->revision, 'new' => $of('new'), 'changed' => $of('changed'), 'unchanged' => count($of('unchanged')), 'bad' => $of('bad')];
        });
    }

    /**
     * Saves what the preview showed. A product that changed since is left as it is and listed. Saving the same
     * upload again answers as before and changes nothing.
     *
     * @return array<string, mixed>
     */
    public function save(ShopActor $actor, int $importId, string $revision): array
    {
        return $this->writer->inCatalog($actor, function () use ($actor, $importId, $revision): array {
            $import = $this->find($actor, $importId);
            if ($import->result !== null) {
                return $import->result;
            }
            if ($import->plan === null || $import->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'The preview has changed. Look at it again before saving.']);
            }
            [$now, $products] = $this->plan($actor, $import->rows, $import->columns);
            $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => [], 'bad' => []];
            $changes = [];
            foreach ($import->plan as $at => $seen) {
                $row = $now[$at];
                $shown = ['line' => $seen['line'], 'sku' => $seen['sku'], 'name' => $seen['name']];
                if ($seen['kind'] === 'bad') {
                    $result['bad'][] = $shown + ['reason' => $seen['reason']];
                } elseif ($row['seen'] === $seen['seen'] && $row['kind'] === $seen['kind'] && $row['kind'] !== 'unchanged') {
                    $result[$row['kind'] === 'new' ? 'created' : 'updated']++;
                    $changes[] = [$row['kind'] === 'new' ? $this->writer->blank($actor) : $products[$row['key']], ($row['kind'] === 'new' ? ['sku' => $row['sku']] : []) + $row['fields']];
                } elseif ($row['kind'] === 'unchanged') {
                    $result['unchanged']++;
                } else {
                    $result['conflicts'][] = $shown + ['reason' => self::conflict($seen, $row), 'changes' => $row['changes']];
                }
            }
            $this->writer->saveAll($actor, $changes, ['via' => 'csv', 'import_id' => (int) $import->id]);
            $import->update(['result' => $result, 'rows' => [], 'plan' => null]);

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $seen  The row in the preview.
     * @param  array<string, mixed>  $now
     */
    private static function conflict(array $seen, array $now): string
    {
        return match (true) {
            $seen['seen'] === null => 'A product with this code was added after the preview.',
            $now['seen'] === null => 'The product with this code is gone or has another code now.',
            $now['kind'] === 'bad' => $now['reason'],
            default => 'This product was changed after the preview.',
        };
    }

    /**
     * @param  list<array{line: int, cells: list<string>, problem: ?string}>  $rows
     * @param  array<string, ?int>  $columns
     * @return array{list<array<string, mixed>>, array<string, Product>} The plan, and the products it was made with.
     */
    private function plan(ShopActor $actor, array $rows, array $columns): array
    {
        $read = RowReader::all($rows, $columns);
        $products = $this->store->byCodes($actor->tenantId, (int) $actor->shopId, array_values(array_unique(array_filter(array_column($read, 'key'), is_string(...)))));
        $external = $this->store->externalSources($actor->tenantId, (int) $actor->shopId);
        $current = array_map(static fn (Product $product): array => [
            'id' => (int) $product->id,
            'external' => in_array((int) $product->product_source_id, $external, true),
            'values' => [
                'sku' => $product->sku, 'name' => $product->name, 'price' => (string) $product->price, 'description' => $product->description,
                'availability' => $product->availability?->status, 'is_active' => (bool) $product->is_active,
            ],
        ], $products);

        return [ImportPlan::of($read, $current), $products];
    }

    private function find(ShopActor $actor, int $importId): CatalogImport
    {
        return CatalogImport::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)
            ->where('user_id', $actor->userId)->where('id', $importId)->firstOrFail();
    }

    /** @param  array<string, ?int>  $columns */
    private function assertFits(array $columns, int $count): void
    {
        $chosen = array_filter($columns, static fn (?int $column): bool => $column !== null);
        if (count($chosen) !== count(array_unique($chosen)) || ($chosen !== [] && max($chosen) >= $count)) {
            throw ValidationException::withMessages(['columns' => 'Choose a different column of the file for each field.']);
        }
    }
}
