<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Setup\ShopActor;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Acceptance;
use App\Domain\Orders\CustomerYes;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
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
        private readonly OrderCreation $creation,
        private readonly QuotePresses $presses,
        private readonly ReplaceableOrders $replaceable,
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

    /**
     * The AI read a yes in the customer messages of its turn: those after the first ID, up to the second.
     *
     * @param  bool  $sends  False when the caller sends the quote that counts itself, at the end of its turn.
     */
    public function byMessage(int $tenantId, int $shopId, int $conversationId, int $afterId, int $throughId, bool $sends = true): Acceptance
    {
        return $this->lock->run($tenantId, $shopId, $conversationId, function (Conversation $chat) use ($afterId, $throughId, $sends): Acceptance {
            $turn = Message::withoutTotalPresses($this->customerMessages($chat)->where('id', '>', $afterId)->where('id', '<=', $throughId));
            $quote = $this->quotes->newest($chat);
            if ($quote === null || ! (clone $turn)->exists()) {
                return Acceptance::refused('no_evidence');
            }

            return $this->byCustomer($chat, (int) $quote->id, CustomerYes::written((int) (clone $turn)->max('id')), [
                'earliest' => (int) (clone $turn)->min('sent_at_ms'),
                // A voice message or a picture alone says nothing.
                'wordless' => ! (clone $turn)->pluck('body')->contains(static fn (?string $body): bool => trim((string) $body) !== ''),
            ], $sends);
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
     * @param  array{earliest?: int, wordless?: bool}  $written  For a typed yes: what the turn holds.
     */
    private function byCustomer(Conversation $chat, int $quoteId, CustomerYes $yes, array $written, bool $sends = true): Acceptance
    {
        $blocked = match (true) {
            $chat->inbox_status === InboxStatus::Closed->value => 'chat_closed',
            $chat->handling_mode !== HandlingMode::Ai->value => 'with_person',
            Message::customerWroteAfter($chat, (int) $yes->messageId) => 'newer_message',
            default => null,
        };
        $result = $this->accept($chat, $quoteId, $yes, $written, $blocked);
        if ($sends && $result->quote !== null && ! $this->quotes->isStillToGo($result->quote)) {
            $this->quotes->send($chat, $result->quote, MessageOrigin::Ai, ['read_through_message_id' => $yes->messageId]);
        }

        return $result;
    }

    /** @param  array{earliest?: int, wordless?: bool}  $written */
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
        // The order it would replace is read first: a person gets the chat, whatever else changed.
        $replacedId = $draft->replaces_order_id ?? $this->replacedBy($chat, $quote);
        $replaced = $replacedId === null ? null : $this->replaceable->lock($chat, $replacedId);
        $conflict = $replaced === null ? null : $this->replaceable->blockedBy($replaced);
        if ($conflict !== null) {
            return Acceptance::refused($conflict);
        }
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
            ($written['wordless'] ?? false) => 'no_words',
            $quote->facts != $facts => 'facts_changed',
            default => null,
        };

        return $refusal === null
            ? Acceptance::ordered($this->order($this->creation->create($chat, $draft, $quote, $yes, $replaced)->id))
            : Acceptance::refused($refusal, $this->quotes->current($chat, $draft, $facts, $yes->isByMember()
                ? ['member_user_id' => $yes->memberId] : ['turn_message_id' => $yes->messageId]));
    }

    /** The draft may have let go of the order that the open quote of the chat names, when that order left pending. */
    private function replacedBy(Conversation $chat, OrderQuote $quote): ?int
    {
        $isOpen = $quote->result === OrderQuote::OPEN && (int) $this->quotes->newest($chat)?->id === (int) $quote->id;

        return $isOpen ? ($quote->facts['replaces_order_id'] ?? null) : null;
    }

    /** The channel took the quote, and everything of the turn was written after it. */
    private function wasSentBefore(OrderQuote $quote, int $earliest): bool
    {
        $delivery = $this->quotes->delivery($quote);

        return $delivery !== null && $delivery->state->isSent() && $delivery->sent_at_ms !== null && $earliest > $delivery->sent_at_ms;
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
