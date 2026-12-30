<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Database\Eloquent\Casts\Attribute;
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
        'replaces_order_id',
        'cancel_requested_message_id',
        'idempotency_key',
        'status',
        'version',
        'payment_status',
        'subtotal',
        'discount',
        'delivery_charge',
        'cod_fee',
        'grand_total',
        'advance_paid',
        'due_amount',
        'cod_collectible',
        'charges_set_by_user_id',
        'total_message_id', 'total_agreed_message_id',
        'total_told_by_user_id',
        'total_told_at',
        'total_told_note',
        'approved_by_user_id',
        'approved_at',
        'approval_note',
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
        'advance_at_approval',
        'advance_received_at_approval',
        'cancelled_at',
        'cancelled_by_type',
        'cancellation_code',
        'cancelled_by_user_id',
        'cancellation_reason',
    ];

    /** A new order, as the database has it, also before it is read back. */
    protected $attributes = ['version' => 1];

    protected $appends = ['overpaid_amount'];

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
            'advance_received_at_approval' => 'decimal:2',
            'version' => 'integer',
            'replaces_order_id' => 'integer',
            'cancel_requested_message_id' => 'integer',
            'approved_at' => 'datetime',
            'total_told_at' => 'datetime',
            'duplicate_phone_warning' => 'boolean',
            'customer_confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return Attribute<?string, never> */
    protected function overpaidAmount(): Attribute
    {
        return Attribute::get(fn (): ?string => (new OrderAmounts)->overpaid($this->grand_total, (string) ($this->advance_paid ?? '0')));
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
