<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use App\Domain\Channels\Models\Channel;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Message extends Model
{
    protected $table = 'messages';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'conversation_id',
        'channel_id',
        'order_id',
        'role',
        'body',
        'attachments',
        'sent_at_ms',
        'read_after_message_id',
        'read_through_message_id',
        'channel_message_id',
        'client_message_id',
        'answers_question_id',
        'metadata',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metadata' => 'array', 'attachments' => 'array', 'sent_at_ms' => 'integer'];
    }

    protected static function booted(): void
    {
        // Our own messages are written now. Messages of customers come with the time of their channel.
        static::creating(static function (self $message): void {
            $message->sent_at_ms ??= now()->getTimestampMs();
        });
        // A quote points to the message that carried it last, whoever saved it: its delivery says if it was sent.
        static::created(static function (self $message): void {
            $quoteId = $message->metadata['quote_id'] ?? null;
            if ($quoteId !== null) {
                OrderQuote::query()->where('tenant_id', $message->tenant_id)->where('conversation_id', $message->conversation_id)
                    ->whereKey($quoteId)->update(['message_id' => $message->id]);
            }
        });
    }

    /**
     * Leaves out presses under a total that was filled in later. Such a press agrees to that total only: it is nothing
     * the customer said about anything else.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public static function withoutTotalPresses(Builder $query): Builder
    {
        return $query->where(static fn (Builder $q): Builder => $q->whereNull('metadata->button')->orWhere('metadata->button', 'not like', 'total:%'));
    }

    /** The customer wrote again after this message. Hold the lock on the conversation. */
    public static function customerWroteAfter(Conversation $chat, int $messageId): bool
    {
        // A press under a total asks for no answer, so it makes no reply outdated.
        return self::withoutTotalPresses(self::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('role', 'customer')->where('id', '>', $messageId))->exists();
    }

    /**
     * A person has answered this message, here or in the channel's own inbox. An answer to an earlier one does not count,
     * and neither does the answer to a question of the AI: a reply that is being prepared for something else still goes out.
     */
    public static function personAnswered(Conversation $chat, int $messageId): bool
    {
        return self::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('role', 'merchant')->where('id', '>', $messageId)->whereNull('answers_question_id')
            ->where(static fn (Builder $q): Builder => $q->whereNull('read_through_message_id')->orWhere('read_through_message_id', '>=', $messageId))
            ->exists();
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    /** @return HasOne<MessageDelivery, $this> Messages of customers have none. */
    public function delivery(): HasOne
    {
        return $this->hasOne(MessageDelivery::class, 'message_id');
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
