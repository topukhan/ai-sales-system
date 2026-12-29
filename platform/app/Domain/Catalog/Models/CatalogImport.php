<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use Illuminate\Database\Eloquent\Model;

/** An uploaded file between its three steps. The browser cannot change what is stored here. */
class CatalogImport extends Model
{
    protected $table = 'catalog_imports';

    protected $fillable = ['tenant_id', 'shop_id', 'user_id', 'headers', 'rows', 'columns', 'plan', 'revision', 'result'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['headers' => 'array', 'rows' => 'array', 'columns' => 'array', 'plan' => 'array', 'result' => 'array'];
    }
}
