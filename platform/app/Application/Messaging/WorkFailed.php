<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * Says what failed without repeating any data. The original error may hold the customer's text, for example inside the
 * SQL of a failed insert, so it is neither kept nor chained. Log and rethrow only this one.
 */
final class WorkFailed extends RuntimeException
{
    public static function during(string $work, Throwable $error): self
    {
        if ($error instanceof self) {
            return $error;
        }

        $code = $error instanceof QueryException ? ' ('.implode(' ', array_slice($error->errorInfo ?? [$error->getCode()], 0, 2)).')' : '';

        return new self(sprintf('%s failed: %s%s in %s:%d', $work, $error::class, $code, basename($error->getFile()), $error->getLine()));
    }
}
