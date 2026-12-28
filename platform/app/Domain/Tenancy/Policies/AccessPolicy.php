<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Policies;

use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;

final class AccessPolicy
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    public function allows(User $user, Permission $action, ?int $shopId = null): bool
    {
        $context = $this->contextStore->tenant();
        if ($context === null || $context->userId !== (int) $user->id) {
            return false;
        }

        return $this->authorizer->allows($context, $action, $shopId);
    }

    public function manageMembership(User $user, TenantMembership $target, ?Role $requestedRole = null): bool
    {
        $context = $this->contextStore->tenant();
        if ($context === null || $context->userId !== (int) $user->id) {
            return false;
        }

        if ((int) $target->tenant_id !== $context->tenantId) {
            return false;
        }

        $targetRole = Role::tryFrom((string) $target->role);
        if ($targetRole === null || ! $this->authorizer->canManageTargetRole($context, $targetRole)) {
            return false;
        }

        if ($requestedRole !== null && ! $this->authorizer->canManageTargetRole($context, $requestedRole)) {
            return false;
        }

        return true;
    }

    public function createMembership(User $user, Role $requestedRole): bool
    {
        $context = $this->contextStore->tenant();
        if ($context === null || $context->userId !== (int) $user->id) {
            return false;
        }

        return $this->authorizer->canManageTargetRole($context, $requestedRole);
    }
}
