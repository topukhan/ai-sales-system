<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Conversations\ServerTexts;
use App\Application\Orders\OrderAcceptance;
use App\Application\Orders\OrderTexts;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\QuoteButton;
use Illuminate\Database\Eloquent\Collection;

/**
 * The buttons under a quote, handled before the AI and without it, so that ordering works during an outage. No
 * transaction may be open: OrderAcceptance takes its own locks.
 */
final class PressReplies
{
    public function __construct(private readonly OrderAcceptance $acceptance) {}

    /** @return ?TurnResult Null when something of the turn is still to be answered. */
    public function for(Turn $turn): ?TurnResult
    {
        $messages = $this->messages($turn);
        $press = $messages->first(static fn (Message $message): bool => QuoteButton::pressedIn($message) !== null);
        $button = QuoteButton::pressedIn($press);
        if ($button === null) {
            return null;
        }
        $isOnlyPresses = $messages->every(static fn (Message $message): bool => QuoteButton::pressedIn($message) !== null);
        if ($button->action === QuoteButton::CHANGE) {
            return $isOnlyPresses && $this->isOfThisChat($turn, $button) ? $this->askWhatToChange($turn) : null;
        }
        $result = $this->acceptance->byButton($turn->tenantId, $turn->shopId, $turn->conversationId, (int) $press->id);

        // A quote that was sent instead stays last, with its buttons.
        return $result->quote !== null || ($result->order !== null && $isOnlyPresses) ? TurnResult::reply('') : null;
    }

    /** @return Collection<int, Message> The newest first. */
    private function messages(Turn $turn): Collection
    {
        return Message::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)->where('role', 'customer')
            ->where('id', '>', $turn->afterMessageId)->where('id', '<=', $turn->throughMessageId)
            ->orderByDesc('sent_at_ms')->orderByDesc('id')->get();
    }

    private function isOfThisChat(Turn $turn, QuoteButton $button): bool
    {
        return OrderQuote::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)
            ->whereKey($button->quoteId)->exists();
    }

    private function askWhatToChange(Turn $turn): TurnResult
    {
        $language = ServerTexts::languageOf($turn->tenantId, $turn->conversationId);

        return TurnResult::reply(OrderTexts::get(OrderTexts::ASK_CHANGE, $language), ['kind' => 'order_change_asked']);
    }
}
