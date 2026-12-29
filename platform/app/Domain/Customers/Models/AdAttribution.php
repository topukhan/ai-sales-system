<?php

declare(strict_types=1);

namespace App\Domain\Customers\Models;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdAttribution extends Model
{
    protected $table = 'ad_attributions';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'conversation_id',
        'channel_type',
        'source',
        'campaign_id',
        'ad_id',
        'referral_payload',
        'captured_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'referral_payload' => 'array',
            'captured_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }
}
