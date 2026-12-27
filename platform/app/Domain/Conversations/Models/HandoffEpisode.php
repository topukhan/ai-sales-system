<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HandoffEpisode extends Model
{
    protected $table = 'handoff_episodes';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'conversation_id',
        'episode_id',
        'reason',
        'triggered_by',
        'started_at',
        'timeout_at',
        'first_human_reply_at',
        'apology_sent_at',
        'resolved_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'timeout_at' => 'datetime',
            'first_human_reply_at' => 'datetime',
            'apology_sent_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }
}
