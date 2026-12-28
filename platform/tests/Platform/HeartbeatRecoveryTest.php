<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Queue\Events\JobPopping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AppProcess;
use Tests\Support\RunsServer;

/** Without the scheduler and a worker nothing is answered, so a dashboard must show when one of them stopped. */
class HeartbeatRecoveryTest extends MessagingTestCase
{
    use RunsServer;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('queue.default', 'database');
    }

    public function test_the_dashboard_warns_when_the_worker_or_the_scheduler_is_silent_for_5_minutes(): void
    {
        $this->assertWarnings(['The worker', 'The scheduler'], 'has never run');

        $this->workerRuns();
        $this->schedulerRuns();
        $this->assertWarnings([]);
        $this->artisan('messages:check')->expectsOutputToContain('Worker: seen less than a minute ago.')
            ->expectsOutputToContain('Scheduler: seen less than a minute ago.');

        $this->minutesPass(4);
        $this->assertWarnings([]);

        $this->minutesPass(1);
        $this->assertWarnings(['The worker', 'The scheduler'], 'for 5 minutes');
        $this->artisan('messages:check')->expectsOutputToContain('queue:work')->assertFailed();

        $this->workerRuns();
        $this->assertWarnings(['The scheduler'], 'for 5 minutes');
        $this->schedulerRuns();
        $this->assertWarnings([]);
    }

    /** It runs, but nothing we need comes out of it. */
    public function test_a_worker_for_another_queue_and_a_sweep_by_hand_do_not_count(): void
    {
        AppProcess::artisan(['queue:work', '--stop-when-empty', '--sleep=0', '--queue=other'], self::SERVER)->answer();
        AppProcess::artisan(['messages:sweep'], self::SERVER)->answer();
        $this->assertWarnings(['The worker', 'The scheduler'], 'has never run');

        AppProcess::artisan(['queue:work', '--once', '--sleep=0', '--queue=other,default'], self::SERVER)->answer();
        $this->assertWarnings(['The scheduler'], 'has never run');
    }

    public function test_a_scheduler_whose_sweep_fails_does_not_count(): void
    {
        $this->workerRuns();
        Schema::rename('webhook_events', 'webhook_events_gone');
        try {
            $this->schedulerRuns();
        } finally {
            Schema::rename('webhook_events_gone', 'webhook_events');
        }

        $this->assertWarnings(['The scheduler'], 'has never run');
    }

    /** A worker looks for work every second. That must not become a write every second. */
    public function test_a_worker_writes_at_most_twice_a_minute(): void
    {
        $writes = 0;
        DB::listen(static function ($query) use (&$writes): void {
            $writes += str_contains($query->sql, 'server_heartbeats') ? 1 : 0;
        });
        foreach (range(1, 60) as $_) {
            event(new JobPopping('database', 'default'));
            $this->travel(1)->seconds();
        }

        $this->assertSame(2, $writes);
    }

    public function test_a_worker_goes_on_when_its_sign_of_life_cannot_be_saved(): void
    {
        Schema::rename('server_heartbeats', 'server_heartbeats_gone');
        try {
            event(new JobPopping('database', 'default'));
        } finally {
            Schema::rename('server_heartbeats_gone', 'server_heartbeats');
        }

        $this->assertSame(0, DB::table('server_heartbeats')->count());
    }

    public function test_without_a_queue_no_worker_is_missed(): void
    {
        config()->set('queue.default', 'sync');

        $this->assertWarnings(['The scheduler'], 'has never run');
    }

    /** @param  list<string>  $who */
    private function assertWarnings(array $who, string $since = ''): void
    {
        $setup = $this->signIn($this->a['user'], $this->a['tenant']->id)->getJson("/merchant/shops/{$this->a['shop']->id}/setup")->assertOk()->json('server_problems');
        $this->assertSame($setup, $this->inbox()['server_problems']);

        $this->assertCount(count($who), $setup, (string) json_encode($setup));
        foreach ($who as $index => $name) {
            $this->assertStringStartsWith($name, $setup[$index]);
            $this->assertStringContainsString($since, $setup[$index]);
        }
    }
}
