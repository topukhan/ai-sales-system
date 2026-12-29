<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\Handoffs;
use App\Application\Conversations\ServerTexts;
use App\Application\Deliveries\Outbox;
use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Acceptance;
use App\Domain\Orders\CustomerYes;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\QuoteButton;
use Illuminate\Database\Eloquent\Builder;

/**
 * The only place that creates an order: from a quote, with the evidence of the customer's yes, after everything was
 * checked again under lock. The evidence is written here, once, and never changed.
 */
final class OrderAcceptance
{
    public function __construct(
        private readonly OrderLock $lock,
        private readonly OrderDrafts $drafts,
        private readonly OrderQuotes $quotes,
        private readonly QuotePricing $pricing,
        private readonly OrderCustomers $customers,
        private readonly Outbox $outbox,
        private readonly Handoffs $handoffs,
        private readonly QuotePresses $presses,
    ) {}

    /**
     * A person entered the order and says how the customer agreed. A press of the button is stored as the evidence.
     * A refused one sends nothing.
     */
    public function byMember(ShopActor $actor, int $conversationId, int $quoteId, string $note): Acceptance
    {
        return $this->lock->forMember($actor, $conversationId, fn (Conversation $chat): Acceptance => $this->accept(
            $chat, $quoteId, $this->yesToMember($chat, $quoteId, $actor->userId, $note),
        ), readsPrices: true);
    }

    /** The customer pressed a button; $messageId is the press, and names the quote. */
    public function byButton(int $tenantId, int $shopId, int $conversationId, int $messageId): Acceptance
    {
        return $this->lock->run($tenantId, $shopId, $conversationId, function (Conversation $chat) use ($messageId): Acceptance {
            $button = QuoteButton::pressedIn($this->customerMessages($chat)->find($messageId));
            if ($button?->action !== QuoteButton::CONFIRM) {
                return Acceptance::refused('no_evidence');
            }

            return $this->byCustomer($chat, $button->quoteId, CustomerYes::pressed($messageId), []);
        }, readsPrices: true);
    }

    /** The AI read a yes in the customer messages of its turn: those after the first ID, up to the second. */
    public function byMessage(int $tenantId, int $shopId, int $conversationId, int $afterId, int $throughId): Acceptance
    {
        return $this->lock->run($tenantId, $shopId, $conversationId, function (Conversation $chat) use ($afterId, $throughId): Acceptance {
            $turn = $this->customerMessages($chat)->where('id', '>', $afterId)->where('id', '<=', $throughId);
            $quote = $this->quotes->newest($chat);
            if ($quote === null || ! (clone $turn)->exists()) {
                return Acceptance::refused('no_evidence');
            }

            return $this->byCustomer($chat, (int) $quote->id, CustomerYes::written((int) (clone $turn)->max('id')), [
                'earliest' => (int) $turn->min('sent_at_ms'),
            ]);
        }, readsPrices: true);
    }

    private function yesToMember(Conversation $chat, int $quoteId, int $userId, string $note): CustomerYes
    {
        $quote = OrderQuote::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->find($quoteId);
        $press = $quote === null ? null : $this->presses->latest($quote);

        return QuoteButton::pressedIn($press)?->action === QuoteButton::CONFIRM
            ? CustomerYes::pressed((int) $press->id, $userId, $note)
            : CustomerYes::enteredBy($userId, $note);
    }

    /**
     * For a yes to the AI. When the yes itself does not count, the quote that does is sent.
     *
     * @param  array{earliest?: int}  $written  For a typed yes: the time of the first message of the turn.
     */
    private function byCustomer(Conversation $chat, int $quoteId, CustomerYes $yes, array $written): Acceptance
    {
        $blocked = match (true) {
            $chat->inbox_status === InboxStatus::Closed->value => 'chat_closed',
            $chat->handling_mode !== HandlingMode::Ai->value => 'with_person',
            Message::customerWroteAfter($chat, (int) $yes->messageId) => 'newer_message',
            default => null,
        };
        $result = $this->accept($chat, $quoteId, $yes, $written, $blocked);
        if ($result->quote !== null && ! $this->quotes->isStillToGo($result->quote)) {
            $this->quotes->send($chat, $result->quote, MessageOrigin::Ai, ['read_through_message_id' => $yes->messageId]);
        }

        return $result;
    }

    /** @param  array{earliest?: int}  $written */
    private function accept(Conversation $chat, int $quoteId, CustomerYes $yes, array $written = [], ?string $blocked = null): Acceptance
    {
        $quote = OrderQuote::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->find($quoteId);
        if ($quote === null) {
            return Acceptance::refused('unknown_quote');
        }
        if ($quote->result === OrderQuote::ACCEPTED) {
            // Already ordered, so this is the answer, whatever has happened in the chat since.
            return Acceptance::ordered($this->order(Order::query()->where('quote_id', $quote->id)->valueOrFail('id')));
        }
        if ($blocked !== null) {
            return Acceptance::refused($blocked);
        }
        $draft = $this->drafts->of($chat);
        $isCurrent = $quote->result === OrderQuote::OPEN && $quote->draft_version === $draft->version
            && (int) $this->quotes->newest($chat)?->id === (int) $quote->id;
        try {
            $facts = $this->pricing->facts($draft);
        } catch (OrderDomainException $e) {
            if ($isCurrent) {
                $quote->close(OrderQuote::OUTDATED, 'unavailable');
            }

            return Acceptance::refused($isCurrent ? 'unavailable' : 'old_quote');
        }
        $refusal = match (true) {
            ! $isCurrent => 'old_quote',
            isset($written['earliest']) && ! $this->wasSentBefore($quote, $written['earliest']) => 'quote_not_sent',
            $quote->facts != $facts => 'facts_changed',
            default => null,
        };

        return $refusal === null
            ? Acceptance::ordered($this->create($chat, $draft, $quote, $yes))
            : Acceptance::refused($refusal, $this->quotes->current($chat, $draft, $facts, $yes->isByMember()
                ? ['member_user_id' => $yes->memberId] : ['turn_message_id' => $yes->messageId]));
    }

    /** The channel took the quote, and everything of the turn was written after it. */
    private function wasSentBefore(OrderQuote $quote, int $earliest): bool
    {
        $delivery = $this->quotes->delivery($quote);

        return $delivery !== null && $delivery->state->isSent() && $delivery->sent_at_ms !== null && $earliest > $delivery->sent_at_ms;
    }

    private function create(Conversation $chat, OrderDraft $draft, OrderQuote $quote, CustomerYes $yes): Order
    {
        $facts = $quote->facts;
        $customerId = $this->customers->for($chat, $facts['phone'], $facts['customer_name']);
        $duplicate = $this->customers->isPhoneOfAnother((int) $chat->tenant_id, $facts['phone'], $customerId);
        $copied = array_flip([
            'subtotal', 'discount', 'delivery_charge', 'cod_fee', 'grand_total', 'advance_paid', 'due_amount', 'cod_collectible',
            'payment_status', 'payment_method', 'advance_rule', 'advance_amount', 'delivery_zone_name', 'customer_name', 'delivery_address',
        ]);
        $order = Order::query()->create(array_intersect_key($facts, $copied) + [
            'tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id,
            'customer_id' => $customerId, 'quote_id' => $quote->id, 'idempotency_key' => "quote:{$quote->id}",
            'status' => OrderStatus::Pending->value, 'normalized_phone' => $facts['phone'], 'duplicate_phone_warning' => $duplicate,
            'customer_yes_source' => $yes->source, 'customer_yes_message_id' => $yes->messageId,
            'customer_yes_note' => $yes->note, 'customer_yes_member_id' => $yes->memberId, 'customer_confirmed_at' => now(),
        ]);
        foreach ($facts['items'] as $line) {
            OrderItem::query()->create([
                'tenant_id' => $chat->tenant_id, 'order_id' => $order->id, 'product_id' => $line['product_id'],
                'product_name_snapshot' => $line['name'], 'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'], 'line_total' => $line['line_total'],
            ]);
        }
        $quote->close(OrderQuote::ACCEPTED);
        $this->drafts->clear($draft);
        $this->record($order, $yes);
        $this->tell($chat, $order, $yes);

        return $this->order($order->id);
    }

    /** "Order received" is saved with the order, so it exists whenever the order does, and only once. */
    private function tell(Conversation $chat, Order $order, CustomerYes $yes): void
    {
        if ($yes->isByMember()) {
            $this->handoffs->answered($chat);
        }
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $this->outbox->add($chat, MessageOrigin::System, OrderTexts::get(OrderTexts::ORDER_RECEIVED, $language, [':order' => (string) $order->id]), [
            'order_id' => $order->id,
            'client_message_id' => "order_received:{$order->id}",
            'metadata' => ['kind' => 'order_received'],
        ]);
    }

    private function record(Order $order, CustomerYes $yes): void
    {
        $events = ['order.created' => [
            'grand_total' => $order->grand_total, 'payment_status' => $order->payment_status,
            'customer_yes' => $yes->source, 'duplicate_phone_warning' => $order->duplicate_phone_warning,
        ]];
        if ($order->duplicate_phone_warning) {
            $events['order.duplicate_phone_warning'] = ['conversation_id' => (int) $order->conversation_id];
        }
        foreach ($events as $event => $metadata) {
            AuditLog::record(new AuditEntry(
                tenantId: (int) $order->tenant_id, event: $event, subjectType: 'order', subjectId: (int) $order->id,
                actorUserId: $yes->memberId, shopId: (int) $order->shop_id, metadata: $metadata,
            ));
        }
    }

    private function order(int|string $id): Order
    {
        return Order::query()->with(['items', 'paymentSubmissions'])->findOrFail($id);
    }

    /** @return Builder<Message> */
    private function customerMessages(Conversation $chat): Builder
    {
        return Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->where('role', 'customer');
    }
}
