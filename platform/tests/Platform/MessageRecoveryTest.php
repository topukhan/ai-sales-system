<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Message;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;

/**
 * The queue is down, the database is down, or a process dies. Everything here runs in processes of its own, like on a
 * server: the webhook, the worker and `php artisan schedule:run`.
 */
class MessageRecoveryTest extends MessagingTestCase
{
    private const SERVER = ['AUTO_REPLY' => 'fixed', 'AUTO_REPLY_TEXT' => self::REPLY, 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database'];

    /** Nothing listens on port 1. Needs the PHP extension redis, or the reason would be another one. */
    private const QUEUE_DOWN = ['QUEUE_CONNECTION' => 'redis', 'REDIS_PORT' => '1', 'REDIS_URL' => ''];

    /** On a server where Redis also keeps the cache and the sessions, all three are gone together. */
    private const REDIS_DOWN = self::QUEUE_DOWN + ['CACHE_STORE' => 'redis', 'SESSION_DRIVER' => 'redis'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(extension_loaded('redis'));
    }

    public function test_a_webhook_that_comes_while_the_queue_is_down_is_answered_once_the_queue_is_back(): void
    {
        $answer = AppProcess::webhook($this->hello(), [...self::SERVER, ...self::REDIS_DOWN])->answer();
        $this->assertSame(200, $answer['status'], $answer['body']);
        $this->assertSame(['customers' => 0, 'replies' => 0], $this->saved());

        // Still down for longer than all attempts would take. That must not use them up.
        foreach (range(1, 2) as $_) {
            $this->minutesPass(10);
            $this->schedulerRuns([...self::QUEUE_DOWN, 'MESSAGE_MAX_ATTEMPTS' => '1']);
        }
        $this->assertSame(['received', 0], [WebhookEvent::query()->sole()->status, WebhookEvent::query()->sole()->attempts]);

        $this->minutesPass(10);
        $this->schedulerRuns();
        $this->workerRuns();
        $this->assertAnsweredOnce();
    }

    /** Meta calls a webhook that takes longer than five seconds failed. */
    public function test_a_queue_that_takes_the_connection_but_never_answers_does_not_delay_the_answer_for_long(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $port = substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
        $start = microtime(true);

        $answer = AppProcess::webhook($this->hello(), [...self::SERVER, ...self::REDIS_DOWN, 'REDIS_PORT' => $port])->answer();

        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertSame([200, 1], [$answer['status'], WebhookEvent::query()->count()]);
        fclose($silent);
    }

    public function test_a_webhook_that_comes_while_the_database_is_down_is_refused_and_works_when_sent_again(): void
    {
        $down = AppProcess::webhook($this->hello(), [...self::SERVER, 'DB_PORT' => '1', 'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'database'])->answer();
        $this->assertSame(500, $down['status']);
        $this->assertStringNotContainsString('Hello', $down['body']);
        $this->assertSame(0, WebhookEvent::query()->count());

        $this->assertSame(200, AppProcess::webhook($this->hello(), self::SERVER)->answer()['status']);
        $this->workerRuns();
        $this->assertAnsweredOnce();
    }

    /** @return array<string, array{string, array{customers: int, replies: int}}> The step, and what is in the chat after it. */
    public static function stepsOfTheWorker(): array
    {
        return [
            'the attempt is counted' => ['attempt saved', ['customers' => 0, 'replies' => 0]],
            'the message is written, not committed' => ['message written', ['customers' => 0, 'replies' => 0]],
            'the message is stored' => ['message saved', ['customers' => 1, 'replies' => 0]],
            'the turn is claimed' => ['claim saved', ['customers' => 1, 'replies' => 0]],
            'the reply is written, not committed' => ['reply written', ['customers' => 1, 'replies' => 0]],
            'the reply is stored' => ['reply saved', ['customers' => 1, 'replies' => 1]],
        ];
    }

    /** @param  array{customers: int, replies: int}  $left */
    #[DataProvider('stepsOfTheWorker')]
    public function test_the_scheduler_finishes_the_work_of_a_worker_that_died_after(string $step, array $left): void
    {
        $this->assertSame(200, AppProcess::webhook($this->hello(), self::SERVER)->answer()['status']);
        $this->assertTrue($this->worker($step)->wasKilled(), "The worker never came to: {$step}.");
        $this->assertSame($left, $this->saved());

        $this->timePassesAndTheSchedulerWorks();
        $this->assertAnsweredOnce();
    }

    public function test_the_scheduler_finishes_a_webhook_whose_process_died_after_the_event_was_saved(): void
    {
        $this->assertTrue(AppProcess::webhook($this->hello(), self::SERVER, 'event saved')->wasKilled());
        $this->assertSame([1, 0], [WebhookEvent::query()->count(), DB::table('jobs')->count()]);

        $this->timePassesAndTheSchedulerWorks();
        $this->assertAnsweredOnce();
    }

    public function test_a_webhook_whose_process_died_while_saving_left_nothing_and_works_when_sent_again(): void
    {
        $this->assertTrue(AppProcess::webhook($this->hello(), self::SERVER, 'event written')->wasKilled());
        $this->assertSame(0, WebhookEvent::query()->count());

        $this->assertSame(200, AppProcess::webhook($this->hello(), self::SERVER)->answer()['status']);
        $this->workerRuns();
        $this->assertAnsweredOnce();
    }

    /** An event that kills its worker every time must not do so forever. */
    public function test_an_event_that_kills_every_worker_ends_and_the_merchant_sees_it(): void
    {
        $twoAttempts = ['MESSAGE_MAX_ATTEMPTS' => '2'];
        AppProcess::webhook($this->hello(), self::SERVER)->answer();
        $this->assertTrue($this->worker('message written')->wasKilled());
        $this->minutesPass(10);
        $this->schedulerRuns($twoAttempts);
        // The first job is over its one try, so the worker removes it and takes the new one.
        $this->assertTrue($this->worker('message written')->wasKilled());

        $this->minutesPass(10);
        $this->schedulerRuns($twoAttempts);
        $this->assertSame(WebhookEvent::FAILED_PERMANENT, WebhookEvent::query()->sole()->status);
        $this->assertSame([1, []], [$this->inbox()['unprocessed_messages'], $this->inbox()['data']]);
    }

    public function test_a_reply_that_kills_every_worker_ends_and_the_chat_waits_with_the_reason(): void
    {
        $twoAttempts = ['MESSAGE_MAX_ATTEMPTS' => '2'];
        AppProcess::webhook($this->hello(), self::SERVER)->answer();
        $this->assertTrue($this->worker('reply written')->wasKilled());
        $this->minutesPass(10);
        $this->schedulerRuns($twoAttempts);
        $this->assertTrue($this->worker('reply written', $twoAttempts)->wasKilled());

        $this->minutesPass(10);
        $this->schedulerRuns($twoAttempts);

        $chat = $this->chat()['conversation'];
        $this->assertSame(['waiting_merchant', 'reply_failed'], [$chat['inbox_status'], $chat['waiting_reason']]);
        $this->assertSame(0, $this->replies());
    }

    public function test_with_automatic_replies_off_a_chat_waits_for_a_person_even_after_a_crash(): void
    {
        $off = ['AUTO_REPLY' => 'off'];
        AppProcess::webhook($this->hello(), [...self::SERVER, ...$off])->answer();
        $this->assertTrue($this->worker('waiting written', $off)->wasKilled());

        $this->timePassesAndTheSchedulerWorks($off);
        $this->assertSame(['customer: Hello'], $this->lines());
        $this->assertSame('auto_reply_off', $this->chat()['conversation']['waiting_reason']);
    }

    /** One message and one reply, and more time and a repeat of the webhook do not change that. */
    private function assertAnsweredOnce(): void
    {
        $this->assertSame(['customer: Hello', 'assistant: '.self::REPLY], $this->lines());

        $this->minutesPass(10);
        $this->schedulerRuns();
        $this->assertSame(200, AppProcess::webhook($this->hello(), self::SERVER)->answer()['status']);
        $this->workerRuns();

        $this->assertSame(['customers' => 1, 'replies' => 1], $this->saved());
        $this->assertSame(1, $this->inbox()['meta']['total']);
        $this->assertSame([0, WebhookEvent::PROCESSED], [DB::table('jobs')->count(), WebhookEvent::query()->sole()->status]);
    }

    /** @return array<string, mixed> */
    private function hello(): array
    {
        return self::page($this->page, self::says('ann', 'mid.1', 'Hello', atMs: 1));
    }

    /** @return array{customers: int, replies: int} */
    private function saved(): array
    {
        return ['customers' => Message::query()->where('role', 'customer')->count(), 'replies' => $this->replies()];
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
        foreach (['webhook_events' => ['received_at', 'processed_at', 'next_attempt_at', 'content_stored_at'], 'conversations' => ['needs_reply_since', 'reply_due_at', 'turn_claimed_until', 'turn_next_check_at']] as $table => $columns) {
            DB::table($table)->update(array_combine($columns, array_map(static fn (string $column) => DB::raw("{$column} - INTERVAL {$minutes} MINUTE"), $columns)));
        }
        foreach (['available_at', 'reserved_at', 'created_at'] as $column) {
            DB::table('jobs')->whereNotNull($column)->decrement($column, $minutes * 60);
        }
    }
}
