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
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Orders\Models\OrderQuote;
use Carbon\CarbonInterface;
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

    /** Words that say "I paid", or a picture while an order or an open quote of this chat asks for money. */
    public function fromMessage(Conversation $chat, Message $message): void
    {
        $saysPaid = PaidWords::saysPaid((string) $message->body);
        if (! $saysPaid && $this->pictureIn($message) === null) {
            return;
        }
        $orders = $this->ordersOf($chat);
        $isQuoted = $this->quoteAsksForMoney($chat);
        if (! $saysPaid && ! $isQuoted && ! $orders->contains(OrderAdvance::isAwaited(...))) {
            return;
        }
        // While a quote asks for money, no order is chosen here: the money waits for the new order, or for a person
        // when an older one awaits money too.
        $this->create($chat, $message, $isQuoted ? new Collection : $orders, null);
    }

    /**
     * Gives a new order what its chat said about money before anyone knew the order. With another open order only what
     * came after its quote asked for money, and only when no other order awaits money; else a person chooses. The new
     * order is locked by having been written here.
     */
    public function attachTo(Conversation $chat, Order $order): void
    {
        $others = $this->ordersOf($chat)->filter(
            static fn (Order $other): bool => $other->id !== $order->id && $other->status !== OrderStatus::Cancelled->value,
        );
        $since = $others->isEmpty() ? null : $this->moneyAskedSince($chat, $order);
        if ($others->isNotEmpty() && ($since === null || $others->contains(OrderAdvance::isAwaited(...)))) {
            return;
        }
        $claims = OrderPaymentSubmission::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->whereNull('order_id')->where('status', OrderPaymentSubmission::SUBMITTED)
            ->when($since !== null, static fn ($query) => $query->where('created_at', '>=', $since))->lockForUpdate()->get();
        foreach ($claims as $claim) {
            $claim->update(['order_id' => $order->id, 'flag' => null]);
        }
        if ($claims->isNotEmpty()) {
            $this->payments->refreshStatus($order);
        }
    }

    /** When the first quote that led to this order, and asks for money, was made; null when its own asks for none. */
    private function moneyAskedSince(Conversation $chat, Order $order): ?CarbonInterface
    {
        $quotes = OrderQuote::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id);
        $own = (clone $quotes)->whereKey($order->quote_id)->first();
        if ($own === null || ! $this->asksForMoney($own)) {
            return null;
        }
        $previous = (int) (clone $quotes)->where('id', '<', $own->id)->where('result', OrderQuote::ACCEPTED)->max('id');

        return (clone $quotes)->where('id', '>', $previous)->where('id', '<=', $own->id)->orderBy('id')->get()
            ->first($this->asksForMoney(...))->created_at;
    }

    private function quoteAsksForMoney(Conversation $chat): bool
    {
        $quote = OrderQuote::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->orderByDesc('id')->first();

        return $quote?->result === OrderQuote::OPEN && $this->asksForMoney($quote);
    }

    private function asksForMoney(OrderQuote $quote): bool
    {
        return $quote->facts['payment_method'] === 'prepaid' || $quote->facts['advance_amount'] !== null;
    }

    /**
     * A person says that this message is about a payment. A claim removed before counts again, for who may remove one.
     */
    public function mark(Conversation $chat, Message $message, int $memberId, bool $mayRestore): OrderPaymentSubmission
    {
        $orders = $this->ordersOf($chat);
        $claim = OrderPaymentSubmission::query()->where('message_id', $message->id)->lockForUpdate()->first();
        if ($claim === null) {
            return $this->create($chat, $message, $orders, $memberId);
        }
        if ($claim->status === OrderPaymentSubmission::REMOVED) {
            if (! $mayRestore) {
                throw new OrderDomainException('Only an Owner or Admin can bring back a removed claim.', 403);
            }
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
        // Messenger gives an address, WhatsApp an ID.
        $canFetch = isset($picture['url']) || isset($picture['media_id']);
        $claim = OrderPaymentSubmission::query()->create([
            'tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id, 'message_id' => $message->id,
            'order_id' => $order?->id, 'method' => 'unknown', 'status' => OrderPaymentSubmission::SUBMITTED,
            'flag' => OrderPaymentSubmission::flagFor($order),
            'image_state' => match (true) {
                $picture === null => null,
                $canFetch => OrderPaymentSubmission::PICTURE_PENDING,
                default => OrderPaymentSubmission::PICTURE_UNAVAILABLE,
            },
            // The scheduler looks only if the job below did not get to it.
            'image_check_at' => $canFetch ? now()->addMinute() : null,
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
