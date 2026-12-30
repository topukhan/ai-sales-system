<?php

declare(strict_types=1);

namespace App\Domain\Channels\Models;

use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property ChannelConnection $connection */
class Channel extends Model
{
    /** Types this version can send to. */
    private const SENDS = ['messenger', 'whatsapp'];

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
        'connection',
        'connection_reason',
        'connection_code',
        'subscribed_at',
        'subscription_code',
    ];

    protected $hidden = ['encrypted_credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'encrypted_credentials' => 'encrypted',
            'config_json' => 'array',
            'connection' => ChannelConnection::class,
            'subscribed_at' => 'datetime',
        ];
    }

    public function canSend(): bool
    {
        return in_array($this->type, self::SENDS, true);
    }

    /** Messages to and from this type go through a company that has to confirm who controls the page or number. */
    public function belongsToMeta(): bool
    {
        return in_array($this->type, ['messenger', 'whatsapp'], true);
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
