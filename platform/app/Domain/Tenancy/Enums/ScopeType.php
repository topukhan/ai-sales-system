<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

enum ScopeType: string
{
    case Tenant = 'tenant';
    case MultiShop = 'multi_shop';
    case Shop = 'shop';
}
