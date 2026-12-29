<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** Either the final answer, in the form the request described, or calls of tools. */
final readonly class AiAnswer
{
    /**
     * @param  ?array<array-key, mixed>  $reply
     * @param  list<ToolCall>  $calls  In the order of the model. One that asks for the answer form came too early.
     */
    private function __construct(public ?array $reply, public array $calls) {}

    /** @param  array<array-key, mixed>  $reply */
    public static function reply(array $reply): self
    {
        return new self($reply, []);
    }

    /** @param  non-empty-list<ToolCall>  $calls */
    public static function calls(array $calls): self
    {
        return new self(null, $calls);
    }
}
