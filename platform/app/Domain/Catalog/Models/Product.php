<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $table = 'products';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'product_source_id',
        'external_product_id',
        'sku',
        'name',
        'description',
        'price',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /** @return BelongsTo<ProductSource, $this> */
    public function productSource(): BelongsTo
    {
        return $this->belongsTo(ProductSource::class, 'product_source_id');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    /** @return HasMany<AvailabilityRecord, $this> */
    public function availabilityRecords(): HasMany
    {
        return $this->hasMany(AvailabilityRecord::class, 'product_id');
    }
}
