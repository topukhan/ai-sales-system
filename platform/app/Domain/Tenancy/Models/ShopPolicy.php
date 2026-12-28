<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopPolicy extends Model
{
    protected $table = 'shop_policies';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'policy_version',
        'refund_policy_text',
        'handoff_timeout_minutes',
        'cod_enabled',
        'cod_fee',
        'advance_rule',
        'advance_amount',
        'advance_payment_mode',
        'free_delivery_enabled',
        'free_delivery_threshold',
        'updated_by_user_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'policy_version' => 'integer',
            'handoff_timeout_minutes' => 'integer',
            'cod_enabled' => 'boolean',
            'cod_fee' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'free_delivery_enabled' => 'boolean',
            'free_delivery_threshold' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }
}
