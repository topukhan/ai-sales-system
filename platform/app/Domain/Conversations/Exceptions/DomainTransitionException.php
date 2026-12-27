<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Exceptions;

use RuntimeException;

final class DomainTransitionException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
