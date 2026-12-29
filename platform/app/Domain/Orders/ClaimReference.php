<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Ai\Words\TextForm;

/** The transaction ID of a payment, however somebody wrote it. */
final class ClaimReference
{
    private const SHORTEST = 6;

    /** Capitals and Latin digits only, or null when nothing is left. */
    public static function key(string $reference): ?string
    {
        $key = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(TextForm::of($reference)));

        return $key === '' ? null : substr($key, 0, 191);
    }

    /** A short word, or one without a digit, is not taken for a transaction ID. */
    public static function isPlausible(string $key): bool
    {
        return strlen($key) >= self::SHORTEST && preg_match('/\d/', $key) === 1;
    }

    /** Does the message hold this reference, as words of its own? */
    public static function isWrittenIn(string $key, string $message): bool
    {
        $pattern = '/(?<![A-Z0-9])'.implode('[ \-]?', str_split($key)).'(?![A-Z0-9])/';

        return preg_match($pattern, strtoupper(TextForm::of($message))) === 1;
    }
}
