<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Contracts;

use App\Domain\Catalog\Models\ProductSource;

interface ProductSourceResolver
{
    public function resolve(ProductSource $source): ProductSourceAdapter;
}
