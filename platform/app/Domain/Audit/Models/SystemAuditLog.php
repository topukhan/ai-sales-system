<?php

declare(strict_types=1);

namespace App\Domain\Audit\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An audit row that belongs to no tenant, for the person who runs the server. It is a table of its own so that every
 * row of audit_logs keeps its tenant, and no tenant screen can show these by mistake.
 */
class SystemAuditLog extends Model
{
    /** A signed webhook for a page or phone number that no shop has as an active channel. */
    public const CHANNEL_NOT_ACTIVE = 'webhook.channel_unknown_or_inactive';

    public const UPDATED_AT = null;

    protected $table = 'system_audit_logs';

    protected $fillable = ['event', 'metadata'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'datetime'];
    }
}
