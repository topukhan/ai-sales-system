<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Contracts;

use App\Domain\Catalog\DTOs\NormalizedCatalogItem;
use App\Domain\Catalog\Models\ProductSource;

interface ProductSourceAdapter
{
    public function fetchProduct(ProductSource $source, string $externalProductId): NormalizedCatalogItem;

    /** @return list<NormalizedCatalogItem> */
    public function fetchCatalog(ProductSource $source): array;
}
