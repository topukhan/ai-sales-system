<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/** One answer for every reason (unknown, used, expired, withdrawn, someone else's, ...), so it reveals nothing. */
final class InvitationUnusableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This invitation cannot be used with this account. Ask the person who invited you for a new one.');
    }
}
