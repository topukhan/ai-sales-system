<?php

declare(strict_types=1);

namespace App\Domain\Channels\Models;

use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Channel extends Model
{
    protected $table = 'channels';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'type',
        'name',
        'external_identifier',
        'encrypted_credentials',
        'config_json',
        'status',
    ];

    protected $hidden = ['encrypted_credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'encrypted_credentials' => 'encrypted',
            'config_json' => 'array',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /** @return HasMany<WebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class, 'channel_id');
    }
}
