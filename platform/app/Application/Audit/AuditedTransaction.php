<?php

declare(strict_types=1);

namespace App\Application\Audit;

use App\Domain\Audit\Contracts\AuditableRejection;
use App\Domain\Audit\Models\AuditLog;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Runs a change in one transaction and records a refused change once nothing can roll that record back.
 *
 * - Inside another AuditedTransaction, the inner one is a savepoint. The outermost one writes the row, once,
 *   after its own commit or rollback, even if the code in between caught the exception.
 * - Inside a plain DB::transaction() it refuses to start: that transaction could still roll the row back.
 *
 * Lock order inside $work: tenant (see TenantLock), shop (see SetupChange), invitation, membership, conversation, order.
 * $work may run again after a deadlock, so it must load what it changes itself.
 */
final class AuditedTransaction
{
    private bool $running = false;

    /** @var array<int, AuditableRejection> */
    private array $rejections = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  int  $attempts  After a deadlock. Pass 1 when $work sends something that must not go out twice.
     * @return T
     */
    public function run(Closure $work, int $attempts = 3): mixed
    {
        if ($this->running) {
            return $this->remembering(static fn (): mixed => DB::transaction($work));
        }

        if (DB::transactionLevel() > 0) {
            throw new LogicException('AuditedTransaction cannot start inside a plain database transaction: the audit row could be rolled back.');
        }

        $this->running = true;

        try {
            return $this->remembering(fn (): mixed => DB::transaction(function () use ($work): mixed {
                $this->rejections = [];

                return $work();
            }, $attempts));
        } finally {
            $this->running = false;
            $this->writeRejections();
        }
    }

    private function remembering(Closure $transaction): mixed
    {
        try {
            return $transaction();
        } catch (AuditableRejection $rejection) {
            $this->rejections[spl_object_id($rejection)] = $rejection;

            throw $rejection;
        }
    }

    private function writeRejections(): void
    {
        [$rejections, $this->rejections] = [$this->rejections, []];

        foreach ($rejections as $rejection) {
            $entry = $rejection->rejection();
            if ($entry === null) {
                continue;
            }

            try {
                AuditLog::record($entry);
            } catch (Throwable $failure) {
                // The change is already undone. The caller still gets the real reason; operators get the failure.
                report($failure);
            }
        }
    }
}
