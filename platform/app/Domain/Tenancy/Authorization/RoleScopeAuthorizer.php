<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Authorization;

use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\M2Action;
use App\Domain\Tenancy\Enums\Role;

final class RoleScopeAuthorizer
{
    public function allows(TenantContext $context, M2Action $action, ?int $shopId = null): bool
    {
        if ($shopId !== null && ! $context->canAccessShop($shopId)) {
            return false;
        }

        return match ($action) {
            M2Action::TenantTransferOrDelete,
            M2Action::ManageOwnerMembership => $context->isOwner(),

            M2Action::ManageTeamMembership,
            M2Action::ManageShop,
            M2Action::ManageSecretsAndChannels,
            M2Action::ManageShopPoliciesAndPricing,
            M2Action::ManageCatalog,
            M2Action::VerifyPayment,
            M2Action::ReadAuditLogs => $context->isOwnerOrAdmin(),

            M2Action::ReadCatalog,
            M2Action::ManageInbox,
            M2Action::ManageOrders => $context->isOwnerOrAdmin() || $context->isStaff(),

            M2Action::DeleteOrder => false,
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
