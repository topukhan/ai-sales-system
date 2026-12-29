<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Import;

/**
 * What a file would do to the products as they are now. Used for the preview, and again when saving: a product
 * that looks different then was changed in between.
 */
final class ImportPlan
{
    /**
     * @param  list<array{line: int, sku: ?string, key: ?string, fields: array<string, mixed>, problem: ?string}>  $rows
     * @param  array<string, array{id: int, external: bool, values: array<string, mixed>}>  $current  By code key.
     * @return list<array<string, mixed>> One entry for each row: kind is new, changed, unchanged or bad.
     */
    public static function of(array $rows, array $current): array
    {
        return array_map(static function (array $row) use ($current): array {
            $product = $row['key'] === null ? null : ($current[$row['key']] ?? null);
            $changes = [];
            foreach ($product === null ? [] : $row['fields'] as $field => $value) {
                if (self::comparable($product['values'][$field]) !== self::comparable($value)) {
                    $changes[$field] = ['from' => $product['values'][$field], 'to' => $value];
                }
            }

            $reason = $row['problem'] ?? match (true) {
                $product === null && ! isset($row['fields']['name'], $row['fields']['price']) => 'A new product needs a name and a price.',
                $product !== null && $product['external'] => 'This product comes from your connected system and is changed there.',
                default => null,
            };
            $kind = match (true) {
                $reason !== null => 'bad',
                $product === null => 'new',
                $changes !== [] => 'changed',
                default => 'unchanged',
            };

            return [
                'line' => $row['line'], 'sku' => $row['sku'], 'key' => $row['key'], 'kind' => $kind, 'reason' => $reason,
                'name' => $row['fields']['name'] ?? $product['values']['name'] ?? null,
                'fields' => $row['fields'], 'changes' => $kind === 'changed' ? $changes : [],
                'product_id' => $product['id'] ?? null,
                'seen' => $product === null ? null : hash('sha256', (string) json_encode([$product['id'], $product['values']], JSON_THROW_ON_ERROR)),
            ];
        }, $rows);
    }

    private static function comparable(mixed $value): mixed
    {
        return is_string($value) ? str_replace("\r\n", "\n", $value) : $value;
    }
}
