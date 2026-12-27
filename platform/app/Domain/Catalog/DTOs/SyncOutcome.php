<?php

declare(strict_types=1);

namespace App\Domain\Catalog\DTOs;

final readonly class SyncOutcome
{
    public function __construct(
        public string $status,
        public ?int $productId = null,
        public ?string $reason = null,
    ) {}

    public static function applied(int $productId): self
    {
        return new self('applied', $productId);
    }

    public static function ignoredStale(int $productId, string $reason): self
    {
        return new self('ignored_stale', $productId, $reason);
    }
}
