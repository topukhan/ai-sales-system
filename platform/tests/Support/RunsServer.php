<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** The webhook, the worker and `php artisan schedule:run` as processes of their own, for a MessagingTestCase. */
trait RunsServer
{
    protected const SERVER = ['AUTO_REPLY' => 'fixed', 'AUTO_REPLY_TEXT' => self::REPLY, 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database'];

    private ?int $writtenAt = null;

    /** @return array<string, mixed> */
    private function hello(): array
    {
        return self::page($this->page, self::says('ann', 'mid.1', 'Hello', atMs: $this->writtenAt ??= now()->getTimestampMs()));
    }

    /** @param  array<string, string>  $environment */
    private function timePassesAndTheSchedulerWorks(array $environment = []): void
    {
        $this->minutesPass(10);
        $this->schedulerRuns($environment);
        $this->workerRuns($environment);
    }

    /** @param  array<string, string>  $environment */
    private function schedulerRuns(array $environment = []): void
    {
        $answer = AppProcess::artisan(['schedule:run'], [...self::SERVER, ...$environment])->answer();
        $this->assertStringContainsString('messages:sweep', $answer['body']);
        $this->assertStringNotContainsString('FAIL', $answer['body']);
    }

    /** @param  array<string, string>  $environment */
    private function workerRuns(array $environment = []): void
    {
        $answer = $this->worker(null, $environment)->answer();
        $this->assertSame(0, $answer['status'], $answer['body']);
    }

    /** @param  array<string, string>  $environment */
    private function worker(?string $dieAt, array $environment = []): AppProcess
    {
        return AppProcess::artisan(['queue:work', '--stop-when-empty', '--sleep=0'], [...self::SERVER, ...$environment], $dieAt);
    }

    /** Instead of waiting, every time that was saved moves into the past. */
    private function minutesPass(int $minutes): void
    {
        foreach (['webhook_events' => ['received_at', 'processed_at', 'next_attempt_at', 'content_stored_at'], 'conversations' => ['needs_reply_since', 'reply_due_at', 'turn_claimed_until', 'turn_next_check_at'],
            'message_deliveries' => ['claimed_at', 'not_before', 'next_check_at'], 'handoff_episodes' => ['started_at', 'timeout_at', 'next_check_at'], 'server_heartbeats' => ['seen_at']] as $table => $columns) {
            DB::table($table)->update(array_combine($columns, array_map(static fn (string $column) => DB::raw("{$column} - INTERVAL {$minutes} MINUTE"), $columns)));
        }
        foreach (['available_at', 'reserved_at', 'created_at'] as $column) {
            DB::table('jobs')->whereNotNull($column)->decrement($column, $minutes * 60);
        }
    }
}
