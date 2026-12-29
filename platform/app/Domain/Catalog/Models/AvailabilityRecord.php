<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AvailabilityRecord extends Model
{
    protected $table = 'availability_records';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'product_id',
        'product_variant_id',
        'source_type',
        'status',
        'stock_count',
        'last_source_version',
        'last_source_occurred_at',
        'synced_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'stock_count' => 'integer',
            'last_source_version' => 'integer',
            'last_source_occurred_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
