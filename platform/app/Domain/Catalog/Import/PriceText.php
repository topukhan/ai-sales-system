<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Import;

use App\Domain\Catalog\SearchText;

/** A price as merchants write it, turned into a decimal text. It is never a floating point number. */
final class PriceText
{
    /** Plain, grouped in thousands (1,000,000) or in the South Asian way (10,00,000). */
    private const AMOUNT = '/^(?:\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})*,\d{3})(?:\.\d{1,2})?$/D';

    /** @return ?string Such as "1250.00". Null when the text is not clearly one price. */
    public static function read(string $written): ?string
    {
        $text = SearchText::latinDigits($written);
        $text = trim((string) preg_replace('/^\s*৳|৳\s*$/u', '', $text, 1));
        if (preg_match(self::AMOUNT, $text) !== 1) {
            return null;
        }

        return bcadd(str_replace(',', '', $text), '0', 2);
    }
}
