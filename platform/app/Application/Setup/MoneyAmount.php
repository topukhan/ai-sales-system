<?php

declare(strict_types=1);

namespace App\Application\Setup;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** An amount a merchant types. Text or a whole number, never a floating point number, which cannot hold 0.10 exactly. */
final class MoneyAmount implements ValidationRule
{
    private const MAXIMUM = '1000000.00';

    public function __construct(private readonly bool $mayBeZero = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! (is_string($value) || is_int($value)) || preg_match('/^\d{1,7}(\.\d{1,2})?$/D', (string) $value) !== 1
            || bccomp((string) $value, self::MAXIMUM, 2) > 0) {
            $fail('Enter an amount from 0 to 1000000, with at most two decimals, such as 60 or 60.50.');
        } elseif (! $this->mayBeZero && bccomp((string) $value, '0', 2) === 0) {
            $fail('Enter an amount above 0.');
        }
    }

    /** The validated value as it is stored, such as "60.00". */
    public static function normalise(string|int|null $value): ?string
    {
        return $value === null ? null : bcadd((string) $value, '0', 2);
    }
}
