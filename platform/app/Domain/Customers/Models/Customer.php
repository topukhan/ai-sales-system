<?php

declare(strict_types=1);

namespace App\Domain\Customers\Models;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $table = 'customers';

    protected $fillable = ['tenant_id', 'normalized_phone', 'display_name'];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return HasMany<ChannelIdentity, $this> */
    public function channelIdentities(): HasMany
    {
        return $this->hasMany(ChannelIdentity::class, 'customer_id');
    }
}
