<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\Channel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Shop extends Model
{
    protected $table = 'shops';

    protected $fillable = ['tenant_id', 'name', 'slug', 'currency', 'locale', 'timezone', 'status'];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return HasOne<ShopPolicy, $this> */
    public function policy(): HasOne
    {
        return $this->hasOne(ShopPolicy::class, 'shop_id');
    }

    /** @return HasMany<Channel, $this> */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class, 'shop_id');
    }

    /** @return HasMany<ProductSource, $this> */
    public function productSources(): HasMany
    {
        return $this->hasMany(ProductSource::class, 'shop_id');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'shop_id');
    }
}
