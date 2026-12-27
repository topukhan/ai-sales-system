<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Context;

use App\Domain\Tenancy\Exceptions\ContextNotResolvedException;

final class ContextStore
{
    private ?TenantContext $tenant = null;

    private ?ShopContext $shop = null;

    public function setTenant(TenantContext $context): void
    {
        $this->tenant = $context;
        if ($this->shop !== null && $this->shop->tenantId !== $context->tenantId) {
            $this->shop = null;
        }
    }

    public function setShop(ShopContext $context): void
    {
        $this->shop = $context;
    }

    public function tenant(): ?TenantContext
    {
        return $this->tenant;
    }

    public function shop(): ?ShopContext
    {
        return $this->shop;
    }

    public function requireTenant(): TenantContext
    {
        if ($this->tenant === null) {
            throw new ContextNotResolvedException('TenantContext is not bound.');
        }

        return $this->tenant;
    }

    public function requireShop(): ShopContext
    {
        if ($this->shop === null) {
            throw new ContextNotResolvedException('ShopContext is not bound.');
        }

        return $this->shop;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->shop = null;
    }
}
