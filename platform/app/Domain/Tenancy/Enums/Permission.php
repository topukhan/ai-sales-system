<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

enum Permission: string
{
    case TenantTransferOrDelete = 'tenant.transfer_or_delete';
    case ManageOwnerMembership = 'membership.manage_owner';
    case ManageTeamMembership = 'membership.manage_team';
    case ManageShop = 'shop.manage';
    case ManageSecretsAndChannels = 'secrets_channels.manage';
    case ManageShopPoliciesAndPricing = 'policies_pricing.manage';
    case ManageCatalog = 'catalog.manage';
    case ReadCatalog = 'catalog.read';
    case VerifyPayment = 'payment.verify';
    case ManageInbox = 'inbox.manage';
    case ManageOrders = 'orders.manage';
    case DeleteOrder = 'orders.delete';
    case ReadAuditLogs = 'audit_logs.read';
}
