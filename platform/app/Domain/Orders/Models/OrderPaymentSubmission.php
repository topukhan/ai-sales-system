<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use App\Domain\Orders\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPaymentSubmission extends Model
{
    public const SUBMITTED = 'submitted';

    public const REJECTED = 'rejected';

    /** A person found that it was no claim. The row stays. */
    public const REMOVED = 'removed';

    public const AFTER_APPROVAL = 'after_approval';

    public const ORDER_CANCELLED = 'order_cancelled';

    public const PICTURE_PENDING = 'pending';

    public const PICTURE_STORED = 'stored';

    /** The picture can only be seen in the inbox of the channel. */
    public const PICTURE_UNAVAILABLE = 'unavailable';

    protected $table = 'order_payment_submissions';

    /** @var list<string> Where the picture is, and the fetching of it, are not for a browser. */
    protected $hidden = ['image_path', 'image_attempts', 'image_check_at'];

    protected $fillable = [
        'tenant_id',
        'shop_id',
        'order_id',
        'conversation_id',
        'message_id',
        'method',
        'reference',
        'reference_key',
        'flag',
        'image_state',
        'image_path',
        'image_attempts',
        'image_check_at',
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
            'image_attempts' => 'integer',
            'image_check_at' => 'datetime',
        ];
    }

    public static function flagFor(?Order $order): ?string
    {
        return match ($order?->status) {
            OrderStatus::Cancelled->value => self::ORDER_CANCELLED,
            OrderStatus::Confirmed->value => self::AFTER_APPROVAL,
            default => null,
        };
    }

    /**
     * @param  iterable<?string>  $keys  Of references.
     * @return list<string> Those of them that more than one claim of the shop carries.
     */
    public static function usedTwice(int $tenantId, int $shopId, iterable $keys): array
    {
        $keys = collect($keys)->filter()->unique()->values()->all();

        return $keys === [] ? [] : self::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->whereIn('reference_key', $keys)
            ->where('status', '!=', self::REMOVED)->groupBy('reference_key')->havingRaw('COUNT(*) > 1')->pluck('reference_key')->all();
    }

    /** @return array{code: string, message: string} */
    public function referenceWarning(): array
    {
        return ['code' => 'reference_used_twice', 'message' => "The payment reference {$this->reference} is used more than once in this shop."];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
