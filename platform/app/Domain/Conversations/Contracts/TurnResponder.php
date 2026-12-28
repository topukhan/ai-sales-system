<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Contracts;

use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;

/**
 * Decides what the customer gets. It must not save or send the reply itself: the answer may take seconds, and
 * meanwhile a person may have taken over. It runs without any lock, and may run again after a crash.
 */
interface TurnResponder
{
    public function respond(Turn $turn): TurnResult;
}
