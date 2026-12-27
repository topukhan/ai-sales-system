<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Context;

final readonly class ShopContext
{
    public function __construct(
        public int $tenantId,
        public int $shopId,
    ) {}
}
