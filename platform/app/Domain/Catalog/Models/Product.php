<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\ProductCode;
use App\Domain\Catalog\SearchText;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    protected $hidden = ['sku_key', 'search_code', 'search_name', 'search_description'];

    protected static function booted(): void
    {
        static::saving(static fn (self $product) => $product->deriveColumns());
    }

    /** Trims the code and fills the columns that codes and searches are compared in. Bulk writes call this themselves. */
    public function deriveColumns(): void
    {
        $this->sku = ProductCode::clean($this->sku);
        $this->sku_key = ProductCode::key($this->sku);
        $this->search_code = SearchText::of($this->sku);
        $this->search_name = SearchText::of($this->name);
        $this->search_description = SearchText::of($this->description);
    }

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

    /** @return HasOne<AvailabilityRecord, $this> The one of the product itself, not of a variant. */
    public function availability(): HasOne
    {
        return $this->hasOne(AvailabilityRecord::class, 'product_id')->whereNull('product_variant_id');
    }

    /** @return HasMany<AvailabilityRecord, $this> */
    public function availabilityRecords(): HasMany
    {
        return $this->hasMany(AvailabilityRecord::class, 'product_id');
    }
}
