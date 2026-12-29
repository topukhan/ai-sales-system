<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Import;

use App\Domain\Catalog\SearchText;

/** Which column holds what, guessed from the names in the first row. The merchant can correct it. */
final class ColumnGuess
{
    /** The fields a file can fill, with the column names we know for each. */
    public const FIELDS = [
        'sku' => ['code', 'sku', 'productcode', 'itemcode', 'কোড', 'পণ্যেরকোড'],
        'name' => ['name', 'productname', 'product', 'title', 'item', 'itemname', 'নাম', 'পণ্যেরনাম'],
        'price' => ['price', 'sellingprice', 'saleprice', 'unitprice', 'pricebdt', 'pricetk', 'দাম', 'মূল্য'],
        'description' => ['description', 'details', 'বিবরণ'],
        'availability' => ['availability', 'stockstatus', 'stock', 'quantity', 'qty', 'instock', 'স্টক', 'পরিমাণ'],
        'is_active' => ['active', 'isactive', 'published'],
    ];

    /**
     * @param  list<string>  $headers
     * @return array<string, ?int> The column of each field, or null.
     */
    public static function from(array $headers): array
    {
        $names = array_map(
            static fn (string $header): string => (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', SearchText::of($header)),
            $headers,
        );
        $columns = [];
        foreach (self::FIELDS as $field => $known) {
            $known = array_map(SearchText::of(...), $known);
            $found = array_keys(array_intersect($names, $known));
            $columns[$field] = $found[0] ?? null;
        }

        return $columns;
    }
}
