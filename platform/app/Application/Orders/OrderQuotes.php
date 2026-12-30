<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\Handoffs;
use App\Application\Conversations\ServerTexts;
use App\Application\Deliveries\DeliveryCheck;
use App\Application\Deliveries\Outbox;
use App\Application\Setup\ShopActor;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\QuoteButton;

/** Stores quotes and sends them. Writing methods need the lock on the conversation. */
final class OrderQuotes
{
    public function __construct(
        private readonly OrderLock $lock,
        private readonly OrderDrafts $drafts,
        private readonly QuotePricing $pricing,
        private readonly QuoteText $text,
        private readonly Outbox $outbox,
        private readonly DeliveryCheck $check,
        private readonly Handoffs $handoffs,
    ) {}

    public function newest(Conversation $chat): ?OrderQuote
    {
        return OrderQuote::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->orderByDesc('id')->first();
    }

    /**
     * A quote of a person. When the channel takes no message any more it is saved and not sent, and the person says
     * how the customer agreed.
     *
     * @return array{quote: OrderQuote, not_sent: ?string}
     */
    public function forMember(ShopActor $actor, int $conversationId, bool $send): array
    {
        return $this->lock->forMember($actor, $conversationId, function (Conversation $chat) use ($actor, $send): array {
            $draft = $this->drafts->of($chat);
            $quote = $this->current($chat, $draft, $this->pricing->facts($draft), ['member_user_id' => $actor->userId]);
            $notSent = $send ? $this->check->channelRefusalFor($chat, $chat->channel) : null;
            if ($send && $notSent === null && ! $this->isOnItsWay($quote)) {
                $chat->update(['inbox_status' => InboxStatus::WaitingCustomer->value, 'waiting_reason' => null]);
                $this->handoffs->answered($chat);
                $this->send($chat, $quote, MessageOrigin::Member, ['metadata' => ['sent_by_user_id' => $actor->userId]]);
            }

            return ['quote' => $quote, 'not_sent' => $notSent];
        }, readsPrices: true);
    }

    /**
     * The same draft with the same facts is the same quote. Otherwise the open one is closed and a new one stored.
     *
     * @param  array<string, mixed>  $facts
     * @param  array{member_user_id?: int, turn_message_id?: int}  $askedBy
     */
    public function current(Conversation $chat, OrderDraft $draft, array $facts, array $askedBy = []): OrderQuote
    {
        $newest = $this->newest($chat);
        if ($newest?->result === OrderQuote::OPEN) {
            $sameDraft = $newest->draft_version === $draft->version;
            if ($sameDraft && $newest->facts == $facts) {
                return $newest;
            }
            $newest->close($sameDraft ? OrderQuote::OUTDATED : OrderQuote::REPLACED, $sameDraft ? 'facts_changed' : 'draft_changed');
        }

        return OrderQuote::query()->create($askedBy + [
            'tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id,
            'draft_version' => $draft->version, 'facts' => $facts, 'result' => OrderQuote::OPEN,
        ]);
    }

    /** @param  array<string, mixed>  $message  More columns of the message. */
    public function send(Conversation $chat, OrderQuote $quote, MessageOrigin $origin, array $message = []): void
    {
        [$text, $metadata] = $this->message($chat, $quote);
        $sent = $this->outbox->add($chat, $origin, $text, ['metadata' => $metadata + ($message['metadata'] ?? [])] + $message);
        $quote->update(['message_id' => $sent->id]);
    }

    /** @return array{string, array<string, mixed>} The quote as a message: its text, and what is stored with it. */
    public function message(Conversation $chat, OrderQuote $quote): array
    {
        $metadata = ['kind' => 'order_quote', 'quote_id' => (int) $quote->id, 'quick_replies' => $this->buttons($chat, $quote)];

        return [$this->text->of($chat, $quote), $metadata];
    }

    /** @return list<array{title: string, payload: string}> "Confirm" and "Change", in the language of the quote. */
    private function buttons(Conversation $chat, OrderQuote $quote): array
    {
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $button = static fn (string $title, string $action): array => [
            'title' => OrderTexts::get($title, $language),
            'payload' => QuoteButton::of((int) $quote->id, $action)->payload(),
        ];

        return [
            $button(OrderTexts::BUTTON_CONFIRM, QuoteButton::CONFIRM),
            $button(OrderTexts::BUTTON_CHANGE, QuoteButton::CHANGE),
        ];
    }

    /** The customer has it or may still get it. */
    public function isOnItsWay(OrderQuote $quote): bool
    {
        return $this->delivery($quote)?->state->isSent() === true || $this->isStillToGo($quote);
    }

    /** It waits to be sent, so sending it again would give the customer two. */
    public function isStillToGo(OrderQuote $quote): bool
    {
        return $this->delivery($quote)?->state->isOnItsWay() === true;
    }

    /** Nobody knows whether the customer got it. */
    public function isUnconfirmed(OrderQuote $quote): bool
    {
        return $this->delivery($quote)?->state === DeliveryState::Unknown;
    }

    public function delivery(OrderQuote $quote): ?MessageDelivery
    {
        return $quote->message_id === null ? null : MessageDelivery::query()->where('message_id', $quote->message_id)->first();
    }
}
