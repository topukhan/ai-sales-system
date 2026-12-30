<?php

declare(strict_types=1);

namespace App\Domain\Customers\Models;

use App\Domain\Channels\Models\Channel;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelIdentity extends Model
{
    protected $table = 'channel_identities';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'channel_id',
        'external_user_id',
        'customer_id',
        'delivered_through_ms',
        'read_through_ms',
        'link_status',
        'expires_at',
    ];

    /** @return array<string, string> Set for a website visitor only: when their token ends. */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
