<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Messaging\WorkFailed;
use App\Application\Orders\Jobs\FetchClaimImageJob;
use App\Domain\Ai\Words\PaidWords;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a customer's message says about money: a claim, never a payment. One per message. Writing methods need the
 * lock on the conversation; the orders of the chat are locked after it, then the claim.
 */
final class PaymentClaims
{
    public function __construct(private readonly PaymentService $payments) {}

    /** Words that say "I paid", or a picture while an order of this chat waits for money. */
    public function fromMessage(Conversation $chat, Message $message): void
    {
        $saysPaid = PaidWords::saysPaid((string) $message->body);
        if (! $saysPaid && $this->pictureIn($message) === null) {
            return;
        }
        $orders = $this->ordersOf($chat);
        if ($saysPaid || $orders->contains(OrderAdvance::isAwaited(...))) {
            $this->create($chat, $message, $orders, null);
        }
    }

    /** A person says that this message is about a payment. A claim removed before counts again. */
    public function mark(Conversation $chat, Message $message, int $memberId): OrderPaymentSubmission
    {
        $orders = $this->ordersOf($chat);
        $claim = OrderPaymentSubmission::query()->where('message_id', $message->id)->lockForUpdate()->first();
        if ($claim === null) {
            return $this->create($chat, $message, $orders, $memberId);
        }
        if ($claim->status === OrderPaymentSubmission::REMOVED) {
            $claim->update(['status' => OrderPaymentSubmission::SUBMITTED, 'verified_by_user_id' => null, 'verified_at' => null, 'rejection_reason' => null]);
            $this->follow($claim, $orders->find($claim->order_id), $memberId);
        }

        return $claim;
    }

    /** Did a message that this turn answers become a claim? */
    public function isInTurn(Turn $turn): bool
    {
        return OrderPaymentSubmission::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)
            ->where('message_id', '>', $turn->afterMessageId)->where('message_id', '<=', $turn->throughMessageId)->exists();
    }

    /** @return Collection<int, Order> Locked. */
    private function ordersOf(Conversation $chat): Collection
    {
        return Order::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * One open order: it is meant. None open and one cancelled: that one, flagged. Else a person chooses.
     *
     * @param  Collection<int, Order>  $orders
     */
    private function create(Conversation $chat, Message $message, Collection $orders, ?int $memberId): OrderPaymentSubmission
    {
        $open = $orders->where('status', '!=', OrderStatus::Cancelled->value);
        $order = match (true) {
            $open->count() === 1 => $open->first(),
            $open->isEmpty() && $orders->count() === 1 => $orders->first(),
            default => null,
        };
        $picture = $this->pictureIn($message);
        $claim = OrderPaymentSubmission::query()->create([
            'tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id, 'message_id' => $message->id,
            'order_id' => $order?->id, 'method' => 'unknown', 'status' => OrderPaymentSubmission::SUBMITTED,
            'flag' => OrderPaymentSubmission::flagFor($order),
            'image_state' => match (true) {
                $picture === null => null,
                isset($picture['url']) => OrderPaymentSubmission::PICTURE_PENDING,
                default => OrderPaymentSubmission::PICTURE_UNAVAILABLE,
            },
            // The scheduler looks only if the job below did not get to it.
            'image_check_at' => isset($picture['url']) ? now()->addMinute() : null,
        ]);
        $this->follow($claim, $order, $memberId);
        if ($claim->image_state === OrderPaymentSubmission::PICTURE_PENDING) {
            $this->fetchAfterCommit((int) $claim->id);
        }

        return $claim;
    }

    private function follow(OrderPaymentSubmission $claim, ?Order $order, ?int $memberId): void
    {
        if ($order !== null) {
            $this->payments->refreshStatus($order);
        }
        AuditLog::record(new AuditEntry(
            tenantId: (int) $claim->tenant_id, event: 'payment.claim_recorded',
            subjectType: $order === null ? 'conversation' : 'order', subjectId: (int) ($order?->id ?? $claim->conversation_id),
            actorUserId: $memberId, shopId: (int) $claim->shop_id, metadata: ['submission_id' => (int) $claim->id],
            actorType: $memberId === null ? 'customer' : 'user',
        ));
    }

    /** @return ?array<string, mixed> The first picture; a sticker is none. */
    private function pictureIn(Message $message): ?array
    {
        return collect($message->attachments ?? [])->firstWhere('type', 'image');
    }

    private function fetchAfterCommit(int $claimId): void
    {
        DB::afterCommit(static function () use ($claimId): void {
            try {
                FetchClaimImageJob::dispatch($claimId);
            } catch (Throwable $e) {
                report(WorkFailed::during('Queueing a payment picture (the scheduler will do it)', $e));
            }
        });
    }
}
