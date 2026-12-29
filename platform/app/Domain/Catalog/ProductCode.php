<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

/** The code a merchant gives a product. It is unique in a shop, whatever the letters' case. */
final class ProductCode
{
    public const MAXIMUM = 128;

    /** Also removes the invisible spaces that spreadsheets leave around a value. */
    public static function clean(?string $code): ?string
    {
        $code = (string) preg_replace('/^[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+$/u', '', (string) $code);

        return $code === '' ? null : $code;
    }

    /** Two codes are the same when their keys are equal. */
    public static function key(?string $code): ?string
    {
        $code = self::clean($code);

        return $code === null ? null : SearchText::of($code, latinDigits: false);
    }
}
