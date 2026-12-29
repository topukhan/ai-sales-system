<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Authorization;

use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Enums\Role;

final class RoleScopeAuthorizer
{
    public function allows(TenantContext $context, Permission $action, ?int $shopId = null): bool
    {
        if ($shopId !== null && ! $context->canAccessShop($shopId)) {
            return false;
        }

        return match ($action) {
            Permission::TenantTransferOrDelete,
            Permission::ManageOwnerMembership => $context->isOwner(),

            Permission::ManageTeamMembership,
            Permission::ManageShop,
            Permission::ManageSecretsAndChannels,
            Permission::ManageShopPoliciesAndPricing,
            Permission::ManageCatalog,
            Permission::VerifyPayment,
            Permission::ReadAuditLogs => $context->isOwnerOrAdmin(),

            Permission::ReadCatalog,
            Permission::ManageInbox,
            Permission::ManageOrders => $context->isOwnerOrAdmin() || $context->isStaff(),

            Permission::DeleteOrder => false,
        };
    }

    public function canManageTargetRole(TenantContext $context, Role $targetRole): bool
    {
        if ($targetRole === Role::Owner) {
            return $context->isOwner();
        }

        return $context->isOwnerOrAdmin();
    }
}
