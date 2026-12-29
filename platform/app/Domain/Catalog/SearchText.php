<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use Normalizer;

/**
 * One way of writing a text, for comparing. It is stored in columns with a binary collation, so that MySQL and
 * MariaDB find the same. Bangla letters such as ড় have two spellings in Unicode, and joiners are invisible.
 */
final class SearchText
{
    private const BANGLA_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

    public static function of(?string $text, bool $latinDigits = true): string
    {
        $text = (string) $text;
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);
        $text = mb_strtolower($composed === false ? $text : $composed);
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text);
        $text = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $text));

        return $latinDigits ? self::latinDigits($text) : $text;
    }

    public static function latinDigits(string $text): string
    {
        return str_replace(self::BANGLA_DIGITS, range('0', '9'), $text);
    }
}
