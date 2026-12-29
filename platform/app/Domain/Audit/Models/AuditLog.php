<?php

declare(strict_types=1);

namespace App\Domain\Audit\Models;

use App\Domain\Audit\AuditEntry;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_logs';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'actor_type',
        'actor_id',
        'event',
        'subject_type',
        'subject_id',
        'metadata',
        'created_at',
    ];

    public static function record(AuditEntry $entry): self
    {
        return self::query()->create($entry->toAttributes());
    }

    /** @param  list<AuditEntry>  $entries  One statement for all of them. */
    public static function recordMany(array $entries): void
    {
        $now = now();
        self::query()->insert(array_map(static fn (AuditEntry $entry): array => [
            ...$entry->toAttributes(),
            'metadata' => json_encode($entry->metadata, JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ], $entries));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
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
