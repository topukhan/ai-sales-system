<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Customers\Models\AdAttribution;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $table = 'conversations';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'channel_id',
        'channel_identity_id',
        'customer_id',
        'inbox_status',
        'handling_mode',
        'conversation_mode',
        'assigned_user_id',
        'visitor_token_hash',
        'visitor_token_expires_at',
        'last_read_message_id',
        'last_customer_message_at',
        'waiting_reason',
        'answered_through_message_id',
        'needs_reply_since',
        'reply_due_at',
        'turn_claim',
        'turn_claimed_until',
        'turn_attempts',
        'turn_next_check_at',
        'ai_outage_id',
        'ai_outage_reason',
        'ai_outage_since',
        'ai_outage_failures',
    ];

    protected $hidden = ['visitor_token_hash', 'turn_claim', 'turn_claimed_until', 'turn_attempts', 'turn_next_check_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'visitor_token_expires_at' => 'datetime',
            'last_customer_message_at' => 'datetime',
            'needs_reply_since' => 'datetime',
            'reply_due_at' => 'datetime',
            'turn_claimed_until' => 'datetime',
            'turn_next_check_at' => 'datetime',
            'ai_outage_since' => 'datetime',
            'ai_outage_failures' => 'integer',
        ];
    }

    /** A new chat for the AI. Hold the lock on the identity, or the customer could get two. */
    public static function startFor(ChannelIdentity $customer): self
    {
        return self::query()->create([
            'tenant_id' => $customer->tenant_id,
            'shop_id' => $customer->shop_id,
            'channel_id' => $customer->channel_id,
            'channel_identity_id' => $customer->id,
            'customer_id' => $customer->customer_id,
            'inbox_status' => InboxStatus::Open->value,
            'handling_mode' => HandlingMode::Ai->value,
            'conversation_mode' => 'browsing',
        ]);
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

    /** @return BelongsTo<ChannelIdentity, $this> */
    public function channelIdentity(): BelongsTo
    {
        return $this->belongsTo(ChannelIdentity::class, 'channel_identity_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** @return HasMany<ConversationSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(ConversationSlot::class, 'conversation_id');
    }

    /** @return HasMany<HandoffEpisode, $this> */
    public function handoffEpisodes(): HasMany
    {
        return $this->hasMany(HandoffEpisode::class, 'conversation_id');
    }

    /** @return HasMany<MerchantQuestion, $this> Questions of the AI that nobody answered yet. */
    public function openQuestions(): HasMany
    {
        return $this->hasMany(MerchantQuestion::class, 'conversation_id')->where('state', MerchantQuestion::OPEN);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'conversation_id');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'conversation_id');
    }

    /** @return HasMany<AdAttribution, $this> */
    public function adAttributions(): HasMany
    {
        return $this->hasMany(AdAttribution::class, 'conversation_id');
    }
}
