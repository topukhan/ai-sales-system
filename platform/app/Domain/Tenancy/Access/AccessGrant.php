<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Access;

use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Exceptions\TeamChangeRejectedException;

/** A role with its scope and shops, in a combination that is allowed. */
final readonly class AccessGrant
{
    /** @param  list<int>  $shopIds */
    private function __construct(
        public Role $role,
        public ScopeType $scopeType,
        public array $shopIds,
    ) {}

    /**
     * @param  array<array-key, int|string>  $shopIds
     *
     * @throws TeamChangeRejectedException
     */
    public static function of(Role $role, ScopeType $scopeType, array $shopIds): self
    {
        $unique = self::normalise($shopIds);

        if ($role !== Role::Staff && $scopeType !== ScopeType::Tenant) {
            throw new TeamChangeRejectedException('Owner and Admin require tenant scope.');
        }
        if ($scopeType === ScopeType::Shop && count($unique) !== 1) {
            throw new TeamChangeRejectedException('Single-shop Staff requires exactly 1 shop_id.');
        }
        if ($scopeType === ScopeType::MultiShop && $unique === []) {
            throw new TeamChangeRejectedException('Multi-shop Staff requires at least 1 shop_id.');
        }

        return new self($role, $scopeType, $scopeType === ScopeType::Tenant ? [] : $unique);
    }

    /**
     * What a membership row says today, even if today's rules would not allow it.
     *
     * @param  array<array-key, int|string>  $shopIds
     */
    public static function stored(Role $role, ScopeType $scopeType, array $shopIds): self
    {
        return new self($role, $scopeType, self::normalise($shopIds));
    }

    /** @return array{role: string, scope_type: string, shop_ids: list<int>} */
    public function toArray(): array
    {
        return ['role' => $this->role->value, 'scope_type' => $this->scopeType->value, 'shop_ids' => $this->shopIds];
    }

    /**
     * @param  array<array-key, int|string>  $shopIds
     * @return list<int>
     */
    private static function normalise(array $shopIds): array
    {
        $unique = array_values(array_unique(array_map(static fn (int|string $id): int => (int) $id, $shopIds)));
        sort($unique);

        return $unique;
    }
}
