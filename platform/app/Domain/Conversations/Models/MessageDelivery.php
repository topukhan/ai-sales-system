<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\MessageOrigin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The only truth about the sending of one message.
 *
 * @property DeliveryState $state
 * @property MessageOrigin $origin
 */
class MessageDelivery extends Model
{
    /** So long an attempt counts as running, and so long we look for evidence. Longer than a job may take. */
    public const CLAIM_SECONDS = 120;

    protected $table = 'message_deliveries';

    protected $fillable = [
        'tenant_id', 'shop_id', 'conversation_id', 'message_id', 'channel_id', 'reference', 'origin', 'state', 'reason', 'provider_code',
        'provider_message_id', 'attempts', 'claim', 'claimed_at', 'not_before', 'next_check_at', 'sent_at_ms',
    ];

    protected $hidden = ['reference', 'claim'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'state' => DeliveryState::class,
            'origin' => MessageOrigin::class,
            'claimed_at' => 'datetime',
            'not_before' => 'datetime',
            'next_check_at' => 'datetime',
            'sent_at_ms' => 'integer',
        ];
    }

    /**
     * The only way a state changes. Hold the lock on the row.
     *
     * @param  array<string, mixed>  $facts  Stored together with the new state.
     * @return bool False when that would be a step back. Nothing is stored then.
     */
    public function moveTo(DeliveryState $next, array $facts = []): bool
    {
        if (! $this->state->mayBecome($next)) {
            return false;
        }

        return $this->fill($facts + ['state' => $next, 'reason' => null, 'provider_code' => null, 'claim' => null, 'not_before' => null, 'next_check_at' => null])->save();
    }

    public function claimIsOver(): bool
    {
        return $this->claimed_at === null || $this->claimed_at->lte(now()->subSeconds(self::CLAIM_SECONDS));
    }

    /** @param  Builder<self>  $query */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereIn('state', DeliveryState::waiting());
    }

    /** @return BelongsTo<Message, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }
}
