<?php

declare(strict_types=1);

namespace App\Domain\Catalog\DTOs;

use App\Domain\Catalog\Enums\AvailabilityStatus;
use Carbon\CarbonImmutable;

final readonly class NormalizedCatalogItem
{
    public function __construct(
        public string $externalProductId,
        public string $name,
        public string $price,
        public bool $isActive,
        public string $sourceType,
        public AvailabilityStatus $availabilityStatus,
        public ?int $stockCount = null,
        public ?int $sourceVersion = null,
        public ?CarbonImmutable $occurredAt = null,
        public ?string $sku = null,
        public ?string $description = null,
    ) {}
}
