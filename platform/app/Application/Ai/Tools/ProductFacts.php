<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Domain\Catalog\DTOs\NormalizedCatalogItem;

/** A product as the model may know it. */
final class ProductFacts
{
    public const PRICE_NOT_SET = 'price not set';

    /** @return array<string, mixed> */
    public static function of(int $productId, NormalizedCatalogItem $item): array
    {
        return [
            'product_id' => $productId,
            'code' => $item->sku ?? 'no code',
            'name' => $item->name,
            // A price of 0 means that nobody entered one. The model must never see it as a price.
            'price' => bccomp($item->price, '0', 2) === 0 ? self::PRICE_NOT_SET : $item->price,
            'availability' => $item->availabilityStatus->value,
        ];
    }
}
