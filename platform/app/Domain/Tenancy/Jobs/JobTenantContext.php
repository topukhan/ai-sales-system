<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Jobs;

use InvalidArgumentException;

final readonly class JobTenantContext
{
    public function __construct(
        public int $tenantId,
        public int $shopId,
        public string $source,
        public string $correlationId,
        public ?string $targetTable = null,
        public ?int $targetEntityId = null,
    ) {
        if ($tenantId <= 0 || $shopId <= 0 || trim($source) === '' || trim($correlationId) === '') {
            throw new InvalidArgumentException('JobTenantContext requires positive tenantId, shopId, source, and correlationId.');
        }
    }
}
