<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\Enums\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SensitiveParameter;

/** One row per invited email in a tenant. Inviting the same email again replaces the row's content and token. */
class TenantInvitation extends Model
{
    protected $table = 'tenant_invitations';

    protected $fillable = [
        'tenant_id', 'email', 'role', 'scope_type', 'shop_ids', 'token_hash', 'invited_by_user_id',
        'expires_at', 'accepted_at', 'accepted_by_user_id', 'withdrawn_at',
    ];

    protected $hidden = ['token_hash'];

    protected $appends = ['status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'shop_ids' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** Only this hash is ever stored, in the table and in the visitor's session. */
    public static function hashToken(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    public function getStatusAttribute(): string
    {
        return match (true) {
            $this->accepted_at !== null => 'accepted',
            $this->withdrawn_at !== null => 'withdrawn',
            ! $this->expires_at->isFuture() => 'expired',
            default => 'pending',
        };
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function invitedRole(): Role
    {
        return Role::from((string) $this->role);
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
