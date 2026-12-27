<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiProviderConfig extends Model
{
    protected $table = 'ai_provider_configs';

    protected $fillable = ['tenant_id', 'shop_id', 'provider', 'model', 'encrypted_api_key', 'is_active', 'rotated_at'];

    protected $hidden = ['encrypted_api_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'encrypted_api_key' => 'encrypted',
            'is_active' => 'boolean',
            'rotated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }
}
