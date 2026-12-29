<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPaymentSubmission extends Model
{
    protected $table = 'order_payment_submissions';

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'order_id',
        'method',
        'reference',
        'attachment_path',
        'status',
        'submitted_amount',
        'verified_amount',
        'verified_by_user_id',
        'verified_at',
        'rejection_reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'submitted_amount' => 'decimal:2',
            'verified_amount' => 'decimal:2',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
