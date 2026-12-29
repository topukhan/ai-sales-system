<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Context;

use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;

final readonly class TenantContext
{
    /** @param list<int> $allowedShopIds */
    public function __construct(
        public int $tenantId,
        public int $membershipId,
        public int $userId,
        public Role $role,
        public ScopeType $scopeType,
        public array $allowedShopIds,
    ) {}

    public function isOwner(): bool
    {
        return $this->role === Role::Owner;
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    public function isStaff(): bool
    {
        return $this->role === Role::Staff;
    }

    public function isOwnerOrAdmin(): bool
    {
        return $this->role === Role::Owner || $this->role === Role::Admin;
    }

    public function canAccessShop(int $shopId): bool
    {
        if ($this->role === Role::Owner || $this->role === Role::Admin) {
            return $this->scopeType === ScopeType::Tenant;
        }

        if ($this->scopeType === ScopeType::Tenant) {
            return true;
        }

        return in_array($shopId, $this->allowedShopIds, true);
    }
}
