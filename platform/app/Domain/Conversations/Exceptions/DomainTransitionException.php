<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Exceptions;

use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Contracts\AuditableRejection;
use RuntimeException;

final class DomainTransitionException extends RuntimeException implements AuditableRejection
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 422,
        private readonly ?AuditEntry $rejection = null,
    ) {
        parent::__construct($message);
    }

    public function rejection(): ?AuditEntry
    {
        return $this->rejection;
    }
}
