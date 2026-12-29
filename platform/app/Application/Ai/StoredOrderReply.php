<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\DTOs\LoopAnswer;
use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Ai\Enums\ReplyTopic;
use App\Domain\Conversations\Turns\TurnResult;

/** What the order tools of one turn stored, as far as the reply of the turn has to carry it. */
final readonly class StoredOrderReply
{
    /**
     * @param  list<string>  $questions  For the team, about products without a price.
     * @param  ?string  $quote  The text of the quote that is to be sent.
     * @param  array<string, mixed>  $quoteMetadata  With its buttons.
     * @param  bool  $isOrdered  "Order received" is saved already.
     */
    public function __construct(
        private array $questions = [],
        private ?string $quote = null,
        private array $quoteMetadata = [],
        private bool $isOrdered = false,
    ) {}

    /** The words of the AI are dropped when the server has said it all and nothing else was asked. */
    public function replaces(LoopAnswer $answer): bool
    {
        return $this->isDone() && ($answer->isRefused || $answer->topic === ReplyTopic::Other || $answer->topic === ReplyTopic::OrderStatus);
    }

    /** The quote comes last, so that its buttons stay under it. */
    public function into(TurnResult $result): TurnResult
    {
        if ($result->handoffReason !== null || (! $this->isDone() && $this->questions === [])) {
            return $result;
        }
        $text = implode("\n\n", array_filter([$result->replyText, $this->quote], static fn (?string $part): bool => (string) $part !== ''));

        return TurnResult::answered(
            $text === '' && $result->replyText === null && ! $this->isOrdered ? null : $text,
            $this->quoteMetadata + $result->metadata,
            [...$this->questions, ...$result->questions],
            $result->announce || $this->questions !== [],
        );
    }

    /**
     * The AI failed after a quote or an order was stored: that still reaches the customer, without an outage notice.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function orFailure(AiFailure $failure, array $metadata): TurnResult
    {
        if (! $this->isDone()) {
            return TurnResult::failed($failure);
        }
        $metadata = $this->quoteMetadata + $metadata;

        return $this->questions === [] ? TurnResult::reply((string) $this->quote, $metadata)
            : TurnResult::answered((string) $this->quote, $metadata, $this->questions);
    }

    private function isDone(): bool
    {
        return $this->quote !== null || $this->isOrdered;
    }
}
