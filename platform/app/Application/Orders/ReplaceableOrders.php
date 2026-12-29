<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\Handoffs;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which order the customer may change or cancel without a person: a pending one without a claim or a payment.
 * Writing methods need the lock on the conversation.
 */
final class ReplaceableOrders
{
    public const NOT_PENDING = 'order_not_pending';

    public const HAS_PAYMENT = 'order_has_payment';

    /** The cancellation codes of the customer. */
    public const REPLACED = 'replaced';

    public const BY_REQUEST = 'customer_request';

    public const BY_CUSTOMER = 'customer';

    /** Is there a quote or an order of this chat that the customer can still change? */
    public function hasChangeable(int $tenantId, int $conversationId): bool
    {
        $chat = ['tenant_id' => $tenantId, 'conversation_id' => $conversationId];

        return OrderQuote::query()->where($chat)->where('result', OrderQuote::OPEN)->exists()
            || Order::query()->where($chat)->where('status', OrderStatus::Pending->value)->exists();
    }

    /** The order of this chat, locked, or null. */
    public function lock(Conversation $chat, int $orderId): ?Order
    {
        return Order::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->whereKey($orderId)->lockForUpdate()->first();
    }

    /** @return ?string Why only a person may touch this order. It is locked. */
    public function blockedBy(Order $order): ?string
    {
        if ($order->status !== OrderStatus::Pending->value) {
            return self::NOT_PENDING;
        }

        return $this->hasClaim($order) || bccomp((string) $order->advance_paid, '0', 2) > 0 ? self::HAS_PAYMENT : null;
    }

    /** One of this order, or one of its chat that nobody has given an order yet. */
    private function hasClaim(Order $order): bool
    {
        // A claim is saved under the lock on the order only, so it is read with a lock too.
        $open = static fn (): Builder => OrderPaymentSubmission::query()
            ->whereNotIn('status', [OrderPaymentSubmission::REJECTED, OrderPaymentSubmission::REMOVED])->lockForUpdate();

        return $open()->where('order_id', $order->id)->get(['id'])->isNotEmpty()
            || $open()->where('tenant_id', $order->tenant_id)->where('conversation_id', $order->conversation_id)
                ->whereNull('order_id')->get(['id'])->isNotEmpty();
    }

    /** @return ?string The same for the order that the draft of the chat is meant to replace. */
    public function conflictOf(Conversation $chat): ?string
    {
        $orderId = OrderDraft::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->value('replaces_order_id');
        $order = $orderId === null ? null : $this->lock($chat, (int) $orderId);

        return $order === null ? null : $this->blockedBy($order);
    }

    /** The draft then stands for an order of its own. */
    public function forgetImpossible(Conversation $chat): void
    {
        if ($this->conflictOf($chat) === null) {
            return;
        }
        $draft = OrderDraft::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->firstOrFail();
        $draft->update(['replaces_order_id' => null, 'version' => $draft->version + 1]);
    }

    /**
     * Takes a change out of the draft again: the mark and what was loaded. The quote stays, so that a yes to it still
     * finds that its order was dealt with.
     *
     * @param  ?int  $orderId  Only a change of this order; null: whichever it is.
     * @return bool Was there such a change?
     */
    public function unload(Conversation $chat, ?int $orderId = null): bool
    {
        $draft = OrderDraft::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->first();
        if ($draft?->replaces_order_id === null || ($orderId !== null && $draft->replaces_order_id !== $orderId)) {
            return false;
        }
        $draft->emptied();

        return true;
    }

    /** Somebody gave the change up, so its quote is over too. */
    public function drop(Conversation $chat, ?int $orderId = null): bool
    {
        if (! $this->unload($chat, $orderId)) {
            return false;
        }
        $quote = OrderQuote::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('result', OrderQuote::OPEN)->orderByDesc('id')->first();
        if (($quote?->facts['replaces_order_id'] ?? null) !== null) {
            $quote->close(OrderQuote::REPLACED, 'change_dropped');
        }

        return true;
    }

    /** At the wish of the customer. The order is locked and was found replaceable. */
    public function cancel(Order $order, string $code, ?int $memberId = null): void
    {
        $order->update([
            'status' => OrderStatus::Cancelled->value, 'version' => $order->version + 1,
            'cancelled_at' => now(), 'cancelled_by_type' => self::BY_CUSTOMER, 'cancellation_code' => $code,
        ]);
        AuditLog::record(new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.cancelled', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $memberId, shopId: (int) $order->shop_id,
            metadata: ['cancelled_by_type' => self::BY_CUSTOMER, 'cancellation_code' => $code],
            actorType: $memberId === null ? self::BY_CUSTOMER : 'user',
        ));
    }

    public static function isConflict(string $reason): bool
    {
        return in_array($reason, [self::NOT_PENDING, self::HAS_PAYMENT], true);
    }

    /**
     * The reason of the handover when the order changed between the question to the customer and their answer. An
     * order that left "pending" was approved or cancelled by a member, and the customer was told so.
     */
    public static function handoffReason(string $conflict): string
    {
        return $conflict === self::NOT_PENDING ? Handoffs::ORDER_ALREADY_HANDLED : $conflict;
    }
}
