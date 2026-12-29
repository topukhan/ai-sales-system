<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

/** The limits of a product, the same for the form, the API and a file. */
final class ProductRules
{
    public const NAME_MAXIMUM = 191;

    public const DESCRIPTION_MAXIMUM = 5000;

    public const PRICE_MAXIMUM = '1000000.00';

    public static function problem(string $field, mixed $value): ?string
    {
        return match (true) {
            $field === 'sku' && mb_strlen((string) $value) > ProductCode::MAXIMUM => 'The code is longer than 128 characters.',
            $field === 'sku' && str_contains((string) $value, "\n") => 'The code has a line break.',
            $field === 'name' && mb_strlen((string) $value) > self::NAME_MAXIMUM => 'The name is longer than 191 characters.',
            $field === 'name' && str_contains((string) $value, "\n") => 'The name has a line break.',
            $field === 'description' && mb_strlen((string) $value) > self::DESCRIPTION_MAXIMUM => 'The description is longer than 5000 characters.',
            $field === 'price' && bccomp((string) $value, self::PRICE_MAXIMUM, 2) > 0 => 'The price is above 1000000.',
            default => null,
        };
    }
}
