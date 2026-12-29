<?php

declare(strict_types=1);

namespace App\Console\Catalog;

use App\Domain\Catalog\Models\CatalogImport;
use Illuminate\Console\Command;

/** Every hour. An uploaded product file is kept for a day. */
final class EraseImports extends Command
{
    protected $signature = 'catalog:erase-imports';

    protected $description = 'Erase uploaded product files that are older than a day';

    public function handle(): int
    {
        $erased = CatalogImport::query()->where('created_at', '<=', now()->subDay())->delete();
        $this->info("Erased {$erased} uploads.");

        return self::SUCCESS;
    }
}
