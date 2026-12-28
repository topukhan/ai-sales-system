<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Whether the scheduler and a worker are alive. Without them messages are saved, but nothing answers or sends them.
 * Kept in the database, because that is the one thing every installation has. One instance per process.
 */
final class Heartbeats
{
    private const WORKER = 'worker';

    private const SCHEDULER = 'scheduler';

    private const SILENT_MINUTES = 5;

    /** A worker looks for work every second and tells it only this often. */
    private const WORKER_TELLS_SECONDS = 30;

    private ?Carbon $workerToldAt = null;

    /** Every worker comes here before it looks for work. One for other queues does nothing for messages. */
    public function onLooking(JobPopping $look): void
    {
        $isOurs = $look->connectionName === config('queue.default') && in_array(config('webhooks.queue', 'default'), explode(',', (string) $look->queue), true);
        if ($isOurs && ($this->workerToldAt === null || $this->workerToldAt->lte(now()->subSeconds(self::WORKER_TELLS_SECONDS)))) {
            $this->workerToldAt = now();
            $this->beat(self::WORKER);
        }
    }

    /** Only a sweep that the scheduler started and that worked is a sign of life. */
    public function onTaskFinished(ScheduledTaskFinished $finished): void
    {
        if (str_contains((string) $finished->task->command, 'messages:sweep') && $finished->task->exitCode === 0) {
            $this->beat(self::SCHEDULER);
        }
    }

    /** @return list<string> For everybody who uses the dashboard. Empty when all is well. */
    public function problems(): array
    {
        $problems = [];
        foreach ($this->minutesSilent() as $name => $minutes) {
            if ($minutes === null || $minutes >= self::SILENT_MINUTES) {
                $since = $minutes === null ? 'has never run' : 'has not run for '.self::duration($minutes);
                $problems[] = "The {$name} of this server {$since}. ".match ($name) {
                    self::WORKER => 'New messages are kept, but nobody is answered and nothing is sent until it runs again.',
                    self::SCHEDULER => 'Messages that failed once are not tried again, and nobody gets an apology for a long wait.',
                }.' Tell the person who runs the server.';
            }
        }

        return $problems;
    }

    /** @return array<string, ?int> Whole minutes since the last sign of life of all that this server needs. Null: none ever. */
    public function minutesSilent(): array
    {
        $seen = DB::table('server_heartbeats')->pluck('seen_at', 'name');
        // Without a queue the jobs run at once, in the process that wants them.
        $needed = config('queue.default') === 'sync' ? [self::SCHEDULER] : [self::WORKER, self::SCHEDULER];

        return array_combine($needed, array_map(
            static fn (string $name): ?int => isset($seen[$name]) ? max(0, (int) Carbon::parse($seen[$name])->diffInMinutes(now())) : null,
            $needed,
        ));
    }

    private function beat(string $name): void
    {
        try {
            DB::table('server_heartbeats')->upsert(['name' => $name, 'seen_at' => now()], ['name'], ['seen_at']);
        } catch (Throwable $e) {
            // The work matters more than telling that it is done.
            report(WorkFailed::during("Saving the sign of life of the {$name}", $e));
        }
    }

    private static function duration(int $minutes): string
    {
        return match (true) {
            $minutes < 120 => "{$minutes} minutes",
            $minutes < 2880 => intdiv($minutes, 60).' hours',
            default => intdiv($minutes, 1440).' days',
        };
    }
}
