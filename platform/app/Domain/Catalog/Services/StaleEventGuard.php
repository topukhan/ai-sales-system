<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Services;

use Carbon\CarbonImmutable;

final class StaleEventGuard
{
    /**
     * Flow C authoritative precedence:
     * 1. When incoming source_version is present, source_version is strictly authoritative
     *    (timestamp skew NEVER rejects a higher version).
     * 2. occurred_at is evaluated ONLY when no incoming source_version is provided.
     * 3. An unversioned event never overwrites a versioned record (fail closed).
     */
    public function isStale(
        ?int $incomingVersion,
        ?CarbonImmutable $incomingOccurredAt,
        ?int $lastVersion,
        ?CarbonImmutable $lastOccurredAt,
    ): bool {
        if ($incomingVersion !== null) {
            if ($lastVersion === null) {
                return false;
            }

            return $incomingVersion <= $lastVersion;
        }

        if ($lastVersion !== null) {
            return true;
        }

        if ($incomingOccurredAt === null || $lastOccurredAt === null) {
            return false;
        }

        return $incomingOccurredAt->lessThanOrEqualTo($lastOccurredAt);
    }
}
