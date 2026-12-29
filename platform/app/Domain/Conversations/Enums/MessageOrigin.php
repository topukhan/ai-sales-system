<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Enums;

/** Who speaks to the customer. It decides what can still stop a message before it is sent. */
enum MessageOrigin: string
{
    case Ai = 'ai';
    /** A fact the customer has to know, for example the apology of a late team. */
    case System = 'system';
    case Member = 'member';

    public function role(): string
    {
        return match ($this) {
            self::Ai => 'assistant',
            self::System => 'system',
            self::Member => 'merchant',
        };
    }
}
