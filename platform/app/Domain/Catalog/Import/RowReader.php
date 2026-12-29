<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Import;

use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\ProductCode;
use App\Domain\Catalog\ProductRules;
use App\Domain\Catalog\SearchText;

/**
 * Turns the cells of a file into product fields. An empty cell says nothing: it does not erase what is stored.
 * Anything unclear makes a bad row, never a guess.
 */
final class RowReader
{
    private const ACTIVE = ['yes' => true, 'true' => true, '1' => true, 'active' => true, 'no' => false, 'false' => false, '0' => false, 'inactive' => false];

    /**
     * @param  list<array{line: int, cells: list<string>, problem: ?string}>  $rows
     * @param  array<string, ?int>  $columns
     * @return list<array{line: int, sku: ?string, key: ?string, fields: array<string, mixed>, problem: ?string}>
     */
    public static function all(array $rows, array $columns): array
    {
        $read = array_map(static fn (array $row): array => self::one($row, $columns), $rows);

        $lines = [];
        foreach ($read as $row) {
            if ($row['key'] !== null) {
                $lines[$row['key']][] = $row['line'];
            }
        }

        // Which of two lines is meant is a guess, so none of them is used.
        return array_map(static function (array $row) use ($lines): array {
            if ($row['key'] !== null && count($lines[$row['key']]) > 1) {
                $row['problem'] = 'This code is on lines '.implode(', ', $lines[$row['key']]).'. Keep one of them.';
            }

            return $row;
        }, $read);
    }

    /** Pieces are not counted here: none means out of stock, any number above it in stock. */
    private static function availability(string $written): ?string
    {
        $text = SearchText::latinDigits($written);
        if (preg_match('/^\d+(?:\.0+)?$/D', $text) === 1) {
            return (trim($text, '0.') === '' ? AvailabilityStatus::OutOfStock : AvailabilityStatus::InStock)->value;
        }

        return AvailabilityStatus::tryFrom(str_replace([' ', '-'], '_', mb_strtolower($written)))?->value;
    }

    /**
     * @param  array{line: int, cells: list<string>, problem: ?string}  $row
     * @param  array<string, ?int>  $columns
     * @return array{line: int, sku: ?string, key: ?string, fields: array<string, mixed>, problem: ?string}
     */
    private static function one(array $row, array $columns): array
    {
        $cell = static fn (string $field): string => isset($columns[$field]) ? ($row['cells'][$columns[$field]] ?? '') : '';
        $sku = ProductCode::clean($cell('sku'));
        $fields = [];
        $problem = $row['problem'] ?? ($sku === null ? 'The code is missing.' : ProductRules::problem('sku', $sku));

        foreach (['name', 'price', 'description', 'availability', 'is_active'] as $field) {
            $written = $cell($field);
            if ($written === '') {
                continue;
            }
            $value = match ($field) {
                'price' => PriceText::read($written),
                'availability' => self::availability($written),
                'is_active' => self::ACTIVE[mb_strtolower($written)] ?? null,
                default => $written,
            };
            $problem ??= match (true) {
                $value !== null => ProductRules::problem($field, $value),
                $field === 'price' => "The price \"{$written}\" is not clear. Write a number such as 1250 or 1,250.50.",
                $field === 'availability' => 'The availability must be "in stock", "low stock", "out of stock" or a number of pieces.',
                default => 'Active must be "yes" or "no".',
            };
            $fields[$field] = $value;
        }

        return ['line' => $row['line'], 'sku' => $sku, 'key' => ProductCode::key($sku), 'fields' => $fields, 'problem' => $problem];
    }
}
