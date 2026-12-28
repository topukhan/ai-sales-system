<?php

declare(strict_types=1);

namespace App\Domain\Audit\Contracts;

use App\Domain\Audit\AuditEntry;
use Throwable;

/** A refused change that carries the facts for its audit row, because the row can only be written after the rollback. */
interface AuditableRejection extends Throwable
{
    /** Null when there is nothing to record, such as input that names no existing record. */
    public function rejection(): ?AuditEntry;
}
