<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;

/** AUTO_REPLY=fixed. */
final readonly class FixedTextResponder implements TurnResponder
{
    public function __construct(private string $text) {}

    public function respond(Turn $turn): TurnResult
    {
        return TurnResult::reply($this->text);
    }
}
