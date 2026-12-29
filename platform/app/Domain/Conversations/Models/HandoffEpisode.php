<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HandoffEpisode extends Model
{
    /** What the apology is called in the messages table. */
    public const APOLOGY = 'handoff_apology';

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
        'next_check_at',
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
            'next_check_at' => 'datetime',
            'first_human_reply_at' => 'datetime',
            'apology_sent_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return Builder<self> The handover that is not finished. A chat has at most one. */
    public static function openOf(Conversation $conversation): Builder
    {
        return self::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)->whereNull('resolved_at');
    }

    /** Unique in its chat, so no message of a kind can be written twice for one handover. */
    public function messageKey(string $kind): string
    {
        return "{$kind}:{$this->conversation_id}:{$this->episode_id}";
    }

    /** False as soon as a person wrote or the handover is over. */
    public function needsApology(): bool
    {
        return $this->resolved_at === null && $this->first_human_reply_at === null;
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }
}
