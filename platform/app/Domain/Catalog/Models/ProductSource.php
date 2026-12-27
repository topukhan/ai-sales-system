<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductSource extends Model
{
    protected $table = 'product_sources';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'name',
        'authority_mode',
        'base_url',
        'encrypted_api_token',
        'encrypted_webhook_secret',
        'status',
    ];

    protected $hidden = ['encrypted_api_token', 'encrypted_webhook_secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'encrypted_api_token' => 'encrypted',
            'encrypted_webhook_secret' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'product_source_id');
    }
}
