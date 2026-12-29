<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditedTransaction;
use App\Application\Conversations\InboxAccess;
use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use Closure;

/** What a person does with claims. None of it changes an amount: only verifying does. */
final class ClaimActions
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly InboxAccess $access,
        private readonly PaymentClaims $claims,
        private readonly PaymentService $payments,
    ) {}

    public function mark(ShopActor $actor, int $messageId, bool $mayRestore): OrderPaymentSubmission
    {
        $message = Message::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)
            ->where('role', 'customer')->findOrFail($messageId);

        return $this->transaction->run(function () use ($actor, $message, $mayRestore): OrderPaymentSubmission {
            $chat = $this->access->lock($actor->tenantId, (int) $actor->shopId, (int) $message->conversation_id, $actor->userId);

            return $this->claims->mark($chat, $message, $actor->userId, $mayRestore)->fresh();
        });
    }

    /** For a claim whose order only a person can know. */
    public function link(ShopActor $actor, int $claimId, int $orderId): OrderPaymentSubmission
    {
        return $this->withClaim($actor, $claimId, $orderId, function (OrderPaymentSubmission $claim, ?Order $order) use ($actor): void {
            if ((int) $claim->order_id === (int) $order->id) {
                return;
            }
            if ($claim->order_id !== null || $claim->status !== OrderPaymentSubmission::SUBMITTED) {
                throw new OrderDomainException('This claim has its order already, or was decided.', 422);
            }
            $claim->update(['order_id' => $order->id, 'flag' => OrderPaymentSubmission::flagFor($order)]);
            $this->payments->refreshStatus($order);
            $this->record($actor, $claim, 'payment.claim_linked');
        });
    }

    /** It was no claim. */
    public function remove(ShopActor $actor, int $claimId, string $reason): OrderPaymentSubmission
    {
        return $this->withClaim($actor, $claimId, null, function (OrderPaymentSubmission $claim, ?Order $order) use ($actor, $reason): void {
            if ($claim->status === OrderPaymentSubmission::REMOVED) {
                return;
            }
            if ($claim->status !== OrderPaymentSubmission::SUBMITTED) {
                throw new OrderDomainException('This payment was decided already and cannot be removed.', 422);
            }
            $claim->update([
                'status' => OrderPaymentSubmission::REMOVED, 'verified_by_user_id' => $actor->userId, 'verified_at' => now(),
                'rejection_reason' => $reason,
            ]);
            if ($order !== null) {
                $this->payments->refreshStatus($order);
            }
            $this->record($actor, $claim, 'payment.claim_removed');
        });
    }

    /**
     * Locks in the order used everywhere: chat, order, claim.
     *
     * @param  ?int  $orderId  Null: the order the claim has, if any.
     * @param  Closure(OrderPaymentSubmission, ?Order): void  $work
     */
    private function withClaim(ShopActor $actor, int $claimId, ?int $orderId, Closure $work): OrderPaymentSubmission
    {
        $claims = fn () => OrderPaymentSubmission::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->whereKey($claimId);
        // The chat of a claim never changes.
        $chatId = $claims()->firstOrFail(['id', 'conversation_id'])->conversation_id;

        return $this->transaction->run(function () use ($actor, $orderId, $work, $claims, $chatId): OrderPaymentSubmission {
            if ($chatId !== null) {
                $this->access->lock($actor->tenantId, (int) $actor->shopId, (int) $chatId, $actor->userId);
            }
            $wanted = $orderId ?? $claims()->value('order_id');
            $order = $wanted === null ? null : Order::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)
                ->whereKey($wanted)->lockForUpdate()->firstOrFail();
            $claim = $claims()->lockForUpdate()->firstOrFail();
            $work($claim, $order);

            return $claim->fresh();
        });
    }

    private function record(ShopActor $actor, OrderPaymentSubmission $claim, string $event): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: $actor->tenantId, event: $event, subjectType: $claim->order_id === null ? 'conversation' : 'order',
            subjectId: (int) ($claim->order_id ?? $claim->conversation_id), actorUserId: $actor->userId, shopId: $actor->shopId,
            metadata: ['submission_id' => (int) $claim->id],
        ));
    }
}
