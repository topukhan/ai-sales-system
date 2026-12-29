<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Tenancy\Context\ContextStore;

/** Who changes the setup of which shop. Without a shop the change is about the business. */
final readonly class ShopActor
{
    public function __construct(
        public int $tenantId,
        public int $userId,
        public ?int $shopId = null,
    ) {}

    public static function inShop(ContextStore $contexts): self
    {
        return new self($contexts->requireTenant()->tenantId, $contexts->requireTenant()->userId, $contexts->requireShop()->shopId);
    }
}
