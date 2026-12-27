<?php

declare(strict_types=1);

namespace App\Domain\Orders\Exceptions;

use RuntimeException;

final class OrderDomainException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
