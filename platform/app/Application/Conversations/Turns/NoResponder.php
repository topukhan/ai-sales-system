<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;

/** AUTO_REPLY=off. */
final class NoResponder implements TurnResponder
{
    public function respond(Turn $turn): TurnResult
    {
        return TurnResult::nothing();
    }
}
