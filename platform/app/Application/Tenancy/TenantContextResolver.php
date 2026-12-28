<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\TenantMembership;

/** Reads what a person may do in a tenant right now, always from the database. */
final class TenantContextResolver
{
    /** Null when the person is not a member, or when the stored role and scope do not fit together. */
    public function resolve(int $tenantId, int $userId): ?TenantContext
    {
        $membership = TenantMembership::query()->where('tenant_id', $tenantId)->where('user_id', $userId)->first();
        if ($membership === null) {
            return null;
        }

        $role = Role::tryFrom((string) $membership->role);
        $scopeType = ScopeType::tryFrom((string) $membership->scope_type);
        if ($role === null || $scopeType === null || ($role !== Role::Staff && $scopeType !== ScopeType::Tenant)) {
            return null;
        }

        return new TenantContext(
            tenantId: $tenantId,
            membershipId: (int) $membership->id,
            userId: $userId,
            role: $role,
            scopeType: $scopeType,
            allowedShopIds: $scopeType === ScopeType::Tenant ? [] : $this->allowedShopIds($membership, $scopeType),
        );
    }

    /** @return list<int> */
    private function allowedShopIds(TenantMembership $membership, ScopeType $scopeType): array
    {
        $shopIds = MembershipShopScope::query()
            ->where('tenant_id', $membership->tenant_id)
            ->where('membership_id', $membership->id)
            ->orderBy('shop_id')
            ->pluck('shop_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        return $scopeType === ScopeType::Shop && count($shopIds) !== 1 ? [] : $shopIds;
    }
}
