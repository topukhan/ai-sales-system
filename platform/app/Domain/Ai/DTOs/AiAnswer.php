<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** Either the final answer, in the form the request described, or calls of tools. */
final readonly class AiAnswer
{
    /**
     * @param  ?array<array-key, mixed>  $reply
     * @param  list<ToolCall>  $calls  In the order of the model. One that asks for the answer form came too early.
     * @param  list<ToolCall>  $replyCalls  How the model wrote the final answer, to tell it why that was refused.
     */
    private function __construct(public ?array $reply, public array $calls, public array $replyCalls = []) {}

    /**
     * @param  array<array-key, mixed>  $reply
     * @param  list<ToolCall>  $replyCalls
     */
    public static function reply(array $reply, array $replyCalls = []): self
    {
        return new self($reply, [], $replyCalls);
    }

    /** @param  non-empty-list<ToolCall>  $calls */
    public static function calls(array $calls): self
    {
        return new self(null, $calls);
    }
}
