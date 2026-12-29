<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\QuoteButton;

/** What the customer pressed under a quote, as signed webhooks brought it into the chat of the quote. */
final class QuotePresses
{
    /** The newest one counts: "Change" after "Confirm" takes the yes back. */
    public function latest(OrderQuote $quote): ?Message
    {
        return Message::query()->where('tenant_id', $quote->tenant_id)->where('conversation_id', $quote->conversation_id)
            ->where('role', 'customer')->whereIn('metadata->button', [
                QuoteButton::of((int) $quote->id, QuoteButton::CONFIRM)->payload(),
                QuoteButton::of((int) $quote->id, QuoteButton::CHANGE)->payload(),
            ])->orderByDesc('sent_at_ms')->orderByDesc('id')->first();
    }
}
