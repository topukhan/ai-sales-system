<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Enums;

enum AvailabilityStatus: string
{
    case InStock = 'in_stock';
    case LowStock = 'low_stock';
    case OutOfStock = 'out_of_stock';

    public static function fromCount(int $count): self
    {
        if ($count <= 0) {
            return self::OutOfStock;
        }

        if ($count <= 5) {
            return self::LowStock;
        }

        return self::InStock;
    }
}
