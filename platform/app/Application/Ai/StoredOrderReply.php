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
     * @param  ?string  $serverText  The quote or the question about cancelling that is to be sent.
     * @param  array<string, mixed>  $serverMetadata  With its buttons.
     * @param  bool  $isTold  What became of an order is saved already.
     */
    public function __construct(
        private array $questions = [],
        private ?string $serverText = null,
        private array $serverMetadata = [],
        private bool $isTold = false,
    ) {}

    /** The words of the AI are dropped when the server has said it all and nothing else was asked. */
    public function replaces(LoopAnswer $answer): bool
    {
        return $this->isDone() && ($answer->isRefused || $answer->topic === ReplyTopic::Other || $answer->topic === ReplyTopic::OrderStatus);
    }

    /** The text of the server comes last, so that its buttons stay under it. */
    public function into(TurnResult $result): TurnResult
    {
        if ($result->handoffReason !== null || (! $this->isDone() && $this->questions === [])) {
            return $result;
        }
        $text = implode("\n\n", array_filter([$result->replyText, $this->serverText], static fn (?string $part): bool => (string) $part !== ''));

        return TurnResult::answered(
            $text === '' && $result->replyText === null && ! $this->isTold ? null : $text,
            $this->serverMetadata + $result->metadata,
            [...$this->questions, ...$result->questions],
            $result->announce || $this->questions !== [],
        );
    }

    /**
     * The AI failed after something of an order was stored: that still reaches the customer, without an outage notice.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function orFailure(AiFailure $failure, array $metadata): TurnResult
    {
        if (! $this->isDone()) {
            return TurnResult::failed($failure);
        }
        $metadata = $this->serverMetadata + $metadata;

        return $this->questions === [] ? TurnResult::reply((string) $this->serverText, $metadata)
            : TurnResult::answered((string) $this->serverText, $metadata, $this->questions);
    }

    private function isDone(): bool
    {
        return $this->serverText !== null || $this->isTold;
    }
}
