<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\Models\OrderPaymentSubmission;

/** Claims as a member of the team sees them. That there is a picture, never where it is. */
final class ClaimViews
{
    private const IN_THE_INBOX = "Look in the channel's inbox.";

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} Newest first. */
    public function list(int $tenantId, int $shopId, ?int $conversationId = null): array
    {
        $query = OrderPaymentSubmission::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId);
        if ($conversationId !== null) {
            $query->where('conversation_id', $conversationId);
        }
        $page = $query->orderByDesc('id')->paginate(20);
        $claims = collect($page->items());
        $twice = OrderPaymentSubmission::usedTwice($tenantId, $shopId, $claims->pluck('reference_key'));

        return [
            'data' => $claims->map(fn (OrderPaymentSubmission $claim): array => $this->of($claim, $twice))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ];
    }

    /**
     * @param  list<string>  $twice  References used more than once.
     * @return array<string, mixed>
     */
    public function of(OrderPaymentSubmission $claim, array $twice = []): array
    {
        $isRepeated = $claim->status !== OrderPaymentSubmission::REMOVED && in_array($claim->reference_key, $twice, true);

        return [
            ...$claim->only([
                'id', 'order_id', 'conversation_id', 'message_id', 'status', 'flag', 'method', 'reference', 'submitted_amount',
                'verified_amount', 'rejection_reason',
            ]),
            'created_at' => $claim->created_at?->toIso8601String(),
            'picture' => $claim->image_state,
            'picture_note' => $claim->image_state === OrderPaymentSubmission::PICTURE_UNAVAILABLE ? self::IN_THE_INBOX : null,
            'warnings' => $isRepeated ? [$claim->referenceWarning()] : [],
        ];
    }
}
