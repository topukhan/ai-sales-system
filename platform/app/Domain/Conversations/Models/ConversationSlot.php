<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationSlot extends Model
{
    protected $table = 'conversation_slots';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'conversation_id',
        'slot_key',
        'slot_value',
        'provenance',
        'expires_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'slot_value' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }
}
