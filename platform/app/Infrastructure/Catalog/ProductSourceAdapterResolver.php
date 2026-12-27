<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog;

use App\Domain\Catalog\Contracts\ProductSourceAdapter;
use App\Domain\Catalog\Contracts\ProductSourceResolver;
use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Catalog\Models\ProductSource;

final class ProductSourceAdapterResolver implements ProductSourceResolver
{
    public function __construct(
        private readonly InternalProductSourceAdapter $internalAdapter,
        private readonly HttpExternalProductSourceAdapter $externalAdapter,
    ) {}

    public function resolve(ProductSource $source): ProductSourceAdapter
    {
        $mode = AuthorityMode::tryFrom((string) $source->authority_mode);

        return match ($mode) {
            AuthorityMode::Internal => $this->internalAdapter,
            AuthorityMode::ExternalApi => $this->externalAdapter,
            null => throw new ProductSourceUnavailableException('Unknown ProductSource authority mode.'),
        };
    }
}
