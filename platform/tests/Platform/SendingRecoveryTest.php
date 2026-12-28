<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\FakeMeta;
use Tests\Support\RunsServer;

/** A worker dies around the moment of sending. The customer must never get the same message twice. */
class SendingRecoveryTest extends MessagingTestCase
{
    use RunsServer;

    public function test_a_worker_that_died_before_its_claim_was_saved_has_sent_nothing_and_another_one_sends(): void
    {
        $this->workerDiesAt('sending written');
        $this->assertSame([['pending'], []], [$this->states(), $this->meta->texts()]);

        $this->timePassesAndTheSchedulerWorks();
        $this->assertSame([['sent'], [self::REPLY]], [$this->states(), $this->meta->texts()]);
    }

    /** @return array<string, array{string, int}> The step, and how many requests Meta has seen by then. */
    public static function stepsAroundTheRequest(): array
    {
        return [
            'directly before the request' => ['sending saved', 0],
            'after the answer, before it was saved' => ['sent written', 1],
        ];
    }

    #[DataProvider('stepsAroundTheRequest')]
    public function test_a_worker_that_died_after_its_claim_leaves_a_message_nobody_knows_about(string $step, int $requests): void
    {
        $this->workerDiesAt($step);
        $this->assertSame([['sending'], $requests], [$this->states(), count($this->meta->texts())]);

        $this->assertUnknownAndNotSentAgain($requests);
    }

    public function test_a_worker_that_died_while_it_waited_for_the_answer_does_not_lead_to_a_second_request(): void
    {
        $this->meta->plan(['do' => 'hang']);
        $this->workerDiesDuringTheRequest();

        $this->assertUnknownAndNotSentAgain(1);
    }

    public function test_an_echo_settles_what_a_dead_worker_left_open_and_nothing_is_sent_again(): void
    {
        $this->meta->plan(['do' => 'hang']);
        $this->workerDiesDuringTheRequest();
        $this->assertUnknownAndNotSentAgain(1);

        $this->messenger($this->echoOf($this->meta->requests('/messages')[0]))->assertOk();
        $this->assertSame([null, 'Sent'], $this->labels());
        $this->assertSame(['ai', 'open', null], $this->summary());

        $this->timePassesAndTheSchedulerWorks();
        $this->assertSame([['sent'], 1], [$this->states(), count($this->meta->texts())]);
        $this->assertCount(1, $this->audit('message.sent'));
    }

    public function test_a_worker_that_died_after_the_answer_was_saved_is_done(): void
    {
        $this->workerDiesAt('sent saved');

        $this->timePassesAndTheSchedulerWorks();
        $this->assertSame([['sent'], [self::REPLY]], [$this->states(), $this->meta->texts()]);
        $this->assertCount(1, $this->audit('message.sent'));
    }

    /** The one that is still being sent counts as such for two minutes. */
    public function test_the_scheduler_leaves_a_running_request_alone(): void
    {
        $this->meta->plan(['do' => 'hold']);
        AppProcess::webhook($this->hello(), self::SERVER)->answer();
        $worker = $this->worker(null);
        $this->meta->waitForMessages(1);

        $this->minutesPass(1);
        // Even when the scheduler looks at it, for example because it had chosen it a moment before the claim.
        DB::table('message_deliveries')->update(['next_check_at' => now()->subMinute()]);
        $this->schedulerRuns();
        $this->workerRuns();
        $this->assertSame([['sending'], 1], [$this->states(), count($this->meta->texts())]);

        $this->meta->release();
        $worker->answer();
        $this->assertSame([['sent'], 1], [$this->states(), count($this->meta->texts())]);
    }

    /** The claim was over, so nobody knew. Then the answer came after all. */
    public function test_an_answer_that_comes_after_the_claim_was_over_still_counts(): void
    {
        $this->meta->plan(['do' => 'hold']);
        AppProcess::webhook($this->hello(), self::SERVER)->answer();
        $worker = $this->worker(null);
        $this->meta->waitForMessages(1);
        $this->minutesPass(10);
        $this->schedulerRuns();
        $this->assertSame(['unknown'], $this->states());

        $this->meta->release();
        $worker->answer();
        $this->assertSame([['sent'], 1], [$this->states(), count($this->meta->texts())]);
        $this->assertSame(['ai', 'open', null], $this->summary());
    }

    /** Too late to be believed: the merchant may have written to the customer another way by now. */
    public function test_a_refusal_that_comes_after_the_claim_was_over_changes_nothing(): void
    {
        $this->meta->plan(FakeMeta::refuse(551) + ['hold' => true]);
        AppProcess::webhook($this->hello(), self::SERVER)->answer();
        $worker = $this->worker(null);
        $this->meta->waitForMessages(1);
        $this->minutesPass(10);
        $this->schedulerRuns();

        $this->meta->release();
        $worker->answer();
        $this->assertSame([['unknown'], ['ai', 'waiting_merchant', 'delivery_unknown'], []], [$this->states(), $this->summary(), $this->audit('message.send_failed')]);
    }

    private function assertUnknownAndNotSentAgain(int $requests): void
    {
        foreach (range(1, 3) as $_) {
            $this->timePassesAndTheSchedulerWorks();
        }

        $this->assertSame([['unknown'], $requests], [$this->states(), count($this->meta->texts())]);
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_unknown'], $this->summary());
        $this->assertSame([], $this->audit('message.sent'));
    }

    private function workerDiesAt(string $step): void
    {
        $this->assertSame(200, AppProcess::webhook($this->hello(), self::SERVER)->answer()['status']);
        $this->assertTrue($this->worker($step)->wasKilled(), "The worker never came to: {$step}.");
    }

    private function workerDiesDuringTheRequest(): void
    {
        $this->assertSame(200, AppProcess::webhook($this->hello(), self::SERVER)->answer()['status']);
        $worker = $this->worker(null);
        $this->meta->waitForMessages(1);
        $worker->kill();
        $this->assertSame(['sending'], $this->states());
    }
}
