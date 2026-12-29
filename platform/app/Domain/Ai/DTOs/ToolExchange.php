<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** A call of an earlier round together with its result. */
final readonly class ToolExchange
{
    public function __construct(public ToolCall $call, public ToolResult $result) {}
}
