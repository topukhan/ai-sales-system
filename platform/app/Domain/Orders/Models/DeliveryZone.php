<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryZone extends Model
{
    protected $table = 'delivery_zones';

    protected $fillable = ['tenant_id', 'shop_id', 'name', 'charge', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'charge' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }
}
