<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The tenant row is the first lock of every change that depends on who may do what.
 * Take it as the first query of the transaction: later plain reads then see everything committed before it.
 */
final class TenantLock
{
    /** For changes to memberships and invitations. Waits for, and blocks, every other holder. */
    public function exclusive(int $tenantId): void
    {
        Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail(['id']);
    }

    /** For changes that only rely on memberships staying as they are. Holders do not block each other. */
    public function shared(int $tenantId): void
    {
        Tenant::query()->whereKey($tenantId)->sharedLock()->firstOrFail(['id']);
    }
}
