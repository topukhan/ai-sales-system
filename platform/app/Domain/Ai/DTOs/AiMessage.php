<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** One message of the chat and who wrote it. */
final readonly class AiMessage
{
    public const CUSTOMER = 'customer';

    public const AI = 'ai';

    public const PERSON = 'person';

    public const SYSTEM = 'system';

    /** @param  self::*  $from */
    public function __construct(public string $from, public string $text) {}
}
