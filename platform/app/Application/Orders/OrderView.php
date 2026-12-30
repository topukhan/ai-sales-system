<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Deliveries\DeliveryText;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Orders\Models\OrderQuote;
use App\Models\User;
use Illuminate\Support\Carbon;

/** What a member sees about one order besides its own columns: the yes, the total that was sent, and who did what. */
final class OrderView
{
    public function __construct(
        private readonly OrderQuotes $quotes,
        private readonly ClaimViews $claims,
        private readonly TotalAgreement $agreement,
    ) {}

    /** @return array<string, mixed> The order, with its items, and more for the screen. */
    public function of(Order $order): array
    {
        $claims = $order->paymentSubmissions->sortByDesc('id')->values();
        $twice = OrderPaymentSubmission::usedTwice((int) $order->tenant_id, (int) $order->shop_id, $claims->pluck('reference_key'));
        $names = User::query()->whereKey(array_filter([
            $order->customer_yes_member_id, $order->approved_by_user_id, $order->cancelled_by_user_id, $order->total_told_by_user_id,
        ]))->pluck('name', 'id');
        $name = static fn (?int $id): ?string => $id === null ? null : (string) ($names[$id] ?? 'Somebody');

        return [
            ...$order->toArray(),
            'approved_by' => $name($order->approved_by_user_id),
            'cancelled_by' => $name($order->cancelled_by_user_id),
            'replaced_by_order_id' => Order::query()->where('tenant_id', $order->tenant_id)->where('replaces_order_id', $order->id)->value('id'),
            'yes' => $this->yes($order, $name($order->customer_yes_member_id)),
            'total_sent' => $this->totalSent($order),
            'total_told_by' => $name($order->total_told_by_user_id),
            'claims' => $claims->map(fn (OrderPaymentSubmission $claim): array => $this->claims->of($claim, $twice))->all(),
        ];
    }

    /** @return ?array<string, mixed> Null when there is no record that the customer agreed. */
    private function yes(Order $order, ?string $member): ?array
    {
        if ($order->customer_yes_source === null) {
            return null;
        }
        $quote = OrderQuote::query()->where('tenant_id', $order->tenant_id)->whereKey($order->quote_id)->first();
        $delivery = $quote === null ? null : $this->quotes->delivery($quote);

        return [
            'source' => $order->customer_yes_source,
            'at' => $order->customer_confirmed_at?->toIso8601String(),
            'member' => $member,
            'note' => $order->customer_yes_note,
            'message' => $this->message($order, $order->customer_yes_message_id),
            'quote' => $quote === null ? null : $this->message($order, $quote->message_id),
            'quote_delivery' => $delivery === null ? null : DeliveryText::of($delivery, $delivery->channel)['label'],
            'total_was_unknown' => $quote !== null && array_key_exists('grand_total', $quote->facts) && $quote->facts['grand_total'] === null,
        ];
    }

    /** @return ?array{label: string, arrived: bool, needs_agreement: bool} For a total that was filled in after the order. */
    private function totalSent(Order $order): ?array
    {
        if ($order->charges_set_by_user_id === null || $order->grand_total === null) {
            return null;
        }
        if ($this->agreement->isGiven($order)) {
            return ['label' => 'Confirmed by the customer in the website chat', 'arrived' => true, 'needs_agreement' => false];
        }
        $message = Message::query()->with(['delivery', 'channel'])->where('tenant_id', $order->tenant_id)->find($order->total_message_id);
        // In a website chat a saved message is no proof that the customer saw the total.
        if ($message !== null && ! $message->channel->belongsToMeta()) {
            return ['label' => 'Shown in the website chat, not confirmed by the customer', 'arrived' => false, 'needs_agreement' => true];
        }
        $delivery = $message?->delivery;

        return ['needs_agreement' => false] + ($delivery === null
            ? ['label' => 'Not sent', 'arrived' => false]
            : ['label' => DeliveryText::of($delivery, $delivery->channel)['label'], 'arrived' => $delivery->state->isSent()]);
    }

    /** @return ?array{body: string, at: string} */
    private function message(Order $order, int|string|null $id): ?array
    {
        $message = $id === null ? null : Message::query()->where('tenant_id', $order->tenant_id)->find($id);

        return $message === null ? null
            : ['body' => (string) $message->body, 'at' => Carbon::createFromTimestampMsUTC($message->sent_at_ms)->toIso8601String()];
    }
}
