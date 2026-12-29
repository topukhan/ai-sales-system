<?php

declare(strict_types=1);

namespace App\Domain\Channels\Models;

use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookEvent extends Model
{
    /** Saved and still to be processed. A merchant's own product sync uses the same word. */
    public const RECEIVED = 'received';

    public const PROCESSED = 'processed';

    /** Every attempt failed. The merchant sees that a message needs attention. */
    public const FAILED_PERMANENT = 'failed_permanent';

    protected $table = 'webhook_events';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'channel_id',
        'product_source_id',
        'event_source',
        'kind',
        'external_event_id',
        'verification_status',
        'status',
        'payload_hash',
        'received_at',
        'processed_at',
        'error_code',
        'encrypted_content',
        'content_stored_at',
        'attempts',
        'next_attempt_at',
    ];

    protected $hidden = ['encrypted_content'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'encrypted_content' => 'encrypted',
            'content_stored_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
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

    /** @return BelongsTo<ProductSource, $this> */
    public function productSource(): BelongsTo
    {
        return $this->belongsTo(ProductSource::class, 'product_source_id');
    }
}
