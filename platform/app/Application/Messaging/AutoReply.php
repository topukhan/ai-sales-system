<?php

declare(strict_types=1);

namespace App\Application\Messaging;

/** Who answers customers on this server. */
enum AutoReply: string
{
    case Off = 'off';
    case Fixed = 'fixed';
    case Ai = 'ai';
}
