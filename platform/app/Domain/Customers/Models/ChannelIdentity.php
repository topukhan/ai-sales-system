<?php

declare(strict_types=1);

namespace App\Domain\Customers\Models;

use App\Domain\Channels\Models\Channel;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChannelIdentity extends Model
{
    protected $table = 'channel_identities';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'channel_id',
        'external_user_id',
        'customer_id',
        'link_status',
    ];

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

    /** @return HasMany<IdentityLinkEvent, $this> */
    public function linkEvents(): HasMany
    {
        return $this->hasMany(IdentityLinkEvent::class, 'channel_identity_id');
    }
}
