<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\OrderDrafts;
use App\Application\Orders\OrderQuotes;
use App\Application\Orders\QuotePricing;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Exceptions\OrderDomainException;

/**
 * Stores the quote of a turn. It is not sent here: the reply of the turn carries it, last, so that its buttons stay.
 * The model is told no amount. The caller holds the locks of TurnOrder.
 */
final class TurnQuote
{
    public function __construct(
        private readonly OrderDrafts $drafts,
        private readonly OrderQuotes $quotes,
        private readonly QuotePricing $pricing,
    ) {}

    public function make(Conversation $chat, int $turnMessageId): ToolResult
    {
        $unpriced = $this->drafts->dropUnorderable($chat);
        $draft = $this->drafts->of($chat);
        if ($draft->missing() !== []) {
            return ToolResult::ok('details_missing', ['missing' => TurnOrder::missing($draft)], $unpriced);
        }

        try {
            $facts = $this->pricing->facts($draft);
        } catch (OrderDomainException $e) {
            return $e->httpStatus === 503 ? ToolResult::refused('source_unavailable')
                : ToolResult::ok('cannot_be_ordered', ['problem' => $e->getMessage()], $unpriced);
        }
        $this->quotes->current($chat, $draft, $facts, ['turn_message_id' => $turnMessageId]);

        return ToolResult::ok('quote_will_be_sent', [], $unpriced);
    }
}
