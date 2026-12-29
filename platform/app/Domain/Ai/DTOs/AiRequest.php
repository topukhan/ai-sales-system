<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** Everything a gateway needs for one request. */
final readonly class AiRequest
{
    /**
     * @param  list<AiMessage>  $messages  The last one is the customer's.
     * @param  list<ToolDefinition>  $tools
     * @param  ToolDefinition  $answer  The form of the final answer to the customer.
     * @param  list<list<ToolExchange>>  $rounds  Earlier calls of this turn with their results.
     * @param  float  $secondsLeft  The request must not take longer.
     * @param  bool  $mustAnswer  No tool may be asked for any more.
     */
    public function __construct(
        public string $system,
        public array $messages,
        public array $tools,
        public ToolDefinition $answer,
        public array $rounds,
        public AiCredentials $credentials,
        public float $secondsLeft,
        public bool $mustAnswer = false,
    ) {}
}
