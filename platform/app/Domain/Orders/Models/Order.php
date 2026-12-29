<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $table = 'orders';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'conversation_id',
        'customer_id',
        'quote_id',
        'idempotency_key',
        'status',
        'payment_status',
        'subtotal',
        'discount',
        'delivery_charge',
        'cod_fee',
        'grand_total',
        'advance_paid',
        'due_amount',
        'cod_collectible',
        'delivery_zone_name',
        'payment_method',
        'customer_name',
        'normalized_phone',
        'delivery_address',
        'duplicate_phone_warning',
        'customer_confirmed_at',
        'customer_yes_source',
        'customer_yes_message_id',
        'customer_yes_note',
        'customer_yes_member_id',
        'advance_rule',
        'advance_amount',
        'cancelled_at',
        'cancelled_by_type',
        'cancellation_reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'delivery_charge' => 'decimal:2',
            'cod_fee' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'advance_paid' => 'decimal:2',
            'due_amount' => 'decimal:2',
            'cod_collectible' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'duplicate_phone_warning' => 'boolean',
            'customer_confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    /** @return HasMany<OrderPaymentSubmission, $this> */
    public function paymentSubmissions(): HasMany
    {
        return $this->hasMany(OrderPaymentSubmission::class, 'order_id');
    }
}
