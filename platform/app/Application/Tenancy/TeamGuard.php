<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Domain\Tenancy\Access\AccessGrant;
use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** The checks every change to a team repeats inside its transaction. */
final class TeamGuard
{
    public function __construct(
        private readonly TenantLock $tenantLock,
        private readonly TenantContextResolver $contexts,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    /**
     * Locks the tenant, then reads the actor's rights again: another change may have removed them since the request began.
     *
     * @throws AuthorizationException
     */
    public function lockAsManager(int $tenantId, int $actorUserId): TenantContext
    {
        $this->tenantLock->exclusive($tenantId);

        $actor = $this->contexts->resolve($tenantId, $actorUserId);
        if ($actor === null || ! $this->authorizer->allows($actor, Permission::ManageTeamMembership)) {
            throw new AuthorizationException;
        }

        return $actor;
    }

    public function mayManageRole(?TenantContext $actor, Role $role): bool
    {
        return $actor !== null
            && $this->authorizer->allows($actor, Permission::ManageTeamMembership)
            && $this->authorizer->canManageTargetRole($actor, $role);
    }

    /** @throws AuthorizationException */
    public function requireRole(TenantContext $actor, Role $role): void
    {
        if (! $this->mayManageRole($actor, $role)) {
            throw new AuthorizationException;
        }
    }

    public function shopsExist(int $tenantId, AccessGrant $grant): bool
    {
        return Shop::query()->where('tenant_id', $tenantId)->whereIn('id', $grant->shopIds)->count() === count($grant->shopIds);
    }

    /** @throws ModelNotFoundException */
    public function requireShops(int $tenantId, AccessGrant $grant): void
    {
        if (! $this->shopsExist($tenantId, $grant)) {
            throw (new ModelNotFoundException)->setModel(Shop::class);
        }
    }
}
