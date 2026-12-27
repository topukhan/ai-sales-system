<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Jobs;

interface TenantAwareJob
{
    public function jobTenantContext(): JobTenantContext;
}
