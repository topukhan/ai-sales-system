<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/** Reads values from a webhook without trusting their type. A wrong type is treated as missing. */
final class Untrusted
{
    private const MAX_KEY_LENGTH = 191;

    /** @return array<array-key, mixed> */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    public static function text(mixed $value, int $maxLength = PHP_INT_MAX): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? mb_substr(trim((string) $value), 0, $maxLength) : '';
    }

    /** An ID as it is stored and searched. A longer one than the column holds is replaced by its hash. */
    public static function key(mixed $value): string
    {
        $key = self::text($value);

        return strlen($key) > self::MAX_KEY_LENGTH ? 'sha256:'.hash('sha256', $key) : $key;
    }

    public static function positiveInt(mixed $value): ?int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $number === false || is_bool($value) ? null : $number;
    }
}
