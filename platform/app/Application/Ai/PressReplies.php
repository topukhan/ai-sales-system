<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Conversations\ServerTexts;
use App\Application\Orders\CustomerCancellation;
use App\Application\Orders\OrderAcceptance;
use App\Application\Orders\OrderTexts;
use App\Application\Orders\ReplaceableOrders;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Orders\CancelButton;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\QuoteButton;
use App\Domain\Orders\TotalButton;
use Illuminate\Database\Eloquent\Collection;

/**
 * The buttons under a quote or under "cancel?", handled before the AI and without it, so that ordering works during an outage. No
 * transaction may be open: the services take their own locks.
 */
final class PressReplies
{
    public function __construct(
        private readonly OrderAcceptance $acceptance,
        private readonly CustomerCancellation $cancellation,
    ) {}

    /** @return ?TurnResult Null when something of the turn is still to be answered. */
    public function for(Turn $turn): ?TurnResult
    {
        $messages = $this->messages($turn);
        $press = $messages->first(self::isPress(...));
        if ($press === null) {
            return null;
        }
        $isOnlyPresses = $messages->every(self::isPress(...));
        $cancel = CancelButton::pressedIn($press);
        if ($cancel !== null) {
            return $this->cancelOrKeep($turn, (int) $press->id, $cancel, $isOnlyPresses);
        }
        $button = QuoteButton::pressedIn($press);
        if ($button->action === QuoteButton::CHANGE) {
            return $isOnlyPresses && $this->isOfThisChat($turn, $button) ? $this->askWhatToChange($turn) : null;
        }
        $result = $this->acceptance->byButton($turn->tenantId, $turn->shopId, $turn->conversationId, (int) $press->id);

        if ($result->refused !== null && ReplaceableOrders::isConflict($result->refused)) {
            return TurnResult::handoff(ReplaceableOrders::handoffReason($result->refused));
        }

        // A quote that was sent instead stays last, with its buttons.
        return $result->quote !== null || ($result->order !== null && $isOnlyPresses) ? TurnResult::reply('') : null;
    }

    private static function isPress(Message $message): bool
    {
        return QuoteButton::pressedIn($message) !== null || CancelButton::pressedIn($message) !== null;
    }

    /** "Yes, cancel" or "No, keep it" under the question of the server. */
    private function cancelOrKeep(Turn $turn, int $messageId, CancelButton $button, bool $isOnlyPresses): ?TurnResult
    {
        if ($button->isKeep) {
            $kept = $this->cancellation->keep($turn->tenantId, $turn->shopId, $turn->conversationId, $button->orderId);

            return $kept === null || ! $isOnlyPresses ? null : TurnResult::reply(
                OrderStatusReply::textOf($kept, ServerTexts::languageOf($turn->tenantId, $turn->conversationId)),
                ['kind' => 'order_status'],
            );
        }
        $outcome = $this->cancellation->byButton($turn->tenantId, $turn->shopId, $turn->conversationId, $messageId, $button->orderId);
        if ($outcome !== null && ReplaceableOrders::isConflict($outcome)) {
            return TurnResult::handoff(ReplaceableOrders::handoffReason($outcome));
        }

        return $outcome === null || ! $isOnlyPresses ? null : TurnResult::reply('');
    }

    /** @return Collection<int, Message> The newest first. */
    private function messages(Turn $turn): Collection
    {
        return Message::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)->where('role', 'customer')
            ->where('id', '>', $turn->afterMessageId)->where('id', '<=', $turn->throughMessageId)
            ->orderByDesc('sent_at_ms')->orderByDesc('id')->get()
            // A press under a total was handled when it arrived.
            ->reject(static fn (Message $message): bool => TotalButton::pressedIn($message) !== null);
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
