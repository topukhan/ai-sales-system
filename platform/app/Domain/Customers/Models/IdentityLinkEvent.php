<?php

declare(strict_types=1);

namespace App\Domain\Customers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdentityLinkEvent extends Model
{
    protected $table = 'identity_link_events';

    protected $fillable = [
        'tenant_id',
        'channel_identity_id',
        'customer_id',
        'verification_method',
        'linked_by_user_id',
        'linked_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['linked_at' => 'datetime'];
    }

    /** @return BelongsTo<ChannelIdentity, $this> */
    public function channelIdentity(): BelongsTo
    {
        return $this->belongsTo(ChannelIdentity::class, 'channel_identity_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
