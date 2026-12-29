<?php

declare(strict_types=1);

namespace App\Domain\Ai\Exceptions;

use RuntimeException;

final class AiGatewayUnavailableException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'ai_gateway_unavailable')
    {
        parent::__construct($message);
    }
}
