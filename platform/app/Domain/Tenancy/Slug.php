<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use Illuminate\Support\Str;

final class Slug
{
    /** The random end keeps it unique and says nothing about names that other businesses use. */
    public static function from(string $name): string
    {
        $readable = trim(substr(Str::slug($name), 0, 100), '-');

        return ($readable === '' ? 'shop' : $readable).'-'.Str::lower(Str::random(8));
    }
}
