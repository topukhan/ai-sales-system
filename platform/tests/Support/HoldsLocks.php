<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Makes two processes act at the same moment. This process first locks a row that all of them need, and lets go only
 * when the server reports that all of them wait, so all are inside the critical step.
 */
trait HoldsLocks
{
    /** @var list<RequestProcess|AppProcess> */
    private array $processes = [];

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($this->processes as $process) {
            $process->stop();
        }

        parent::tearDown();
    }

    /**
     * Starts the processes in the given order while the row is locked. The next one starts when the one before it waits.
     *
     * @param  array<string, int|string>  $row
     * @param  array<array-key, Closure(): (RequestProcess|AppProcess)>  $starts
     * @return array<array-key, array{status: int, body: string}>
     */
    private function whileHolding(string $table, array $row, array $starts, ?string $index = null): array
    {
        return array_map(static fn (RequestProcess|AppProcess $process): array => $process->answer(), $this->startedWhileHolding($table, $row, $starts, $index));
    }

    /**
     * @param  array<string, int|string>  $row
     * @param  array<array-key, Closure(): (RequestProcess|AppProcess)>  $starts
     * @param  ?string  $index  The index a foreign key uses, when the processes wait for the check of that key.
     * @return array<array-key, RequestProcess|AppProcess> They run on, with the row free.
     */
    private function startedWhileHolding(string $table, array $row, array $starts, ?string $index): array
    {
        DB::beginTransaction();
        DB::table($table)->when($index, static fn ($query) => $query->forceIndex($index))->where($row)->lockForUpdate()->sole();

        $started = [];
        foreach ($starts as $name => $start) {
            $this->processes[] = $started[$name] = $start();
            $this->waitUntilBlocked(count($started), $started[$name]);
        }

        DB::commit();

        return $started;
    }

    private function waitUntilBlocked(int $count, RequestProcess|AppProcess $latest): void
    {
        $deadline = microtime(true) + 20;
        do {
            $blocked = $this->blockedConnections();
            if ($blocked === $count) {
                return;
            }
            if (! $latest->isRunning()) {
                $this->fail('The process finished without waiting for the lock: '.json_encode($latest->answer()));
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->fail("Expected {$count} processes to wait for a lock, saw {$blocked}.");
    }

    /**
     * How many connections to this database wait for a row lock right now, from a live source on each server.
     * information_schema.INNODB_TRX has both, but as a cache that test runs side by side keep from refreshing.
     */
    private function blockedConnections(): int
    {
        if (! str_contains((string) DB::selectOne('SELECT VERSION() AS v')->v, 'MariaDB')) {
            return (int) DB::selectOne(
                "SELECT COUNT(DISTINCT l.THREAD_ID) AS n FROM performance_schema.data_locks l
                 JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE l.LOCK_STATUS = 'WAITING' AND t.PROCESSLIST_DB = DATABASE()",
            )->n;
        }

        $waiting = [];
        foreach (explode('---TRANSACTION ', (string) DB::selectOne('SHOW ENGINE INNODB STATUS')->Status) as $transaction) {
            if (preg_match('/^LOCK WAIT .*^MariaDB thread id (\d+)/ms', $transaction, $match) === 1) {
                $waiting[] = (int) $match[1];
            }
        }

        return DB::table('information_schema.PROCESSLIST')->where('DB', DB::getDatabaseName())->whereIn('ID', $waiting)->count();
    }
}
