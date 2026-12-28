<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $table = 'tenants';

    protected $fillable = ['name', 'slug', 'status', 'created_by_user_id', 'creation_key'];

    /** @return HasMany<Shop, $this> */
    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class, 'tenant_id');
    }

    /** @return HasMany<TenantMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class, 'tenant_id');
    }

    /** @return HasMany<AiProviderConfig, $this> */
    public function aiProviderConfigs(): HasMany
    {
        return $this->hasMany(AiProviderConfig::class, 'tenant_id');
    }
}
