<?php

declare(strict_types=1);

namespace App\Domain\Ai\Exceptions;

use App\Domain\Ai\Enums\AiFailure;
use RuntimeException;

/** Never give it a previous exception: those of an HTTP client carry the request and with it the key. */
final class AiFailedException extends RuntimeException
{
    public function __construct(public readonly AiFailure $reason)
    {
        parent::__construct("The AI gave no answer: {$reason->value}.");
    }
}
