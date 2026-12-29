<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;
use Tests\Support\RunsServer;

/** Two processes send, or change what is to be sent, at the same moment. See HoldsLocks. */
class SameMomentSendingTest extends MessagingTestCase
{
    use HoldsLocks, RunsServer;

    public function test_two_workers_with_the_same_message_send_it_once(): void
    {
        $chatId = $this->replyIsReadyToGo();
        DB::table('jobs')->insert([...(array) DB::table('jobs')->sole(), 'id' => null]);

        $this->whileHolding('conversations', ['id' => $chatId], [$this->oneJob(...), $this->oneJob(...)]);

        $this->assertSame([['sent'], [self::REPLY]], [$this->states(), $this->meta->texts()]);
    }

    /** The first worker waits for Meta while the second one looks for something to send. */
    public function test_a_second_worker_sends_nothing_while_a_request_is_running(): void
    {
        $this->replyIsReadyToGo();
        DB::table('jobs')->insert([...(array) DB::table('jobs')->sole(), 'id' => null]);
        $this->meta->plan(['do' => 'hold']);

        $first = $this->oneJob();
        $this->meta->waitForMessages(1);
        $this->oneJob()->answer();
        $this->assertSame([['sending'], 1], [$this->states(), count($this->meta->texts())]);

        $this->meta->release();
        $first->answer();
        $this->assertSame([['sent'], 1], [$this->states(), count($this->meta->texts())]);
    }

    public function test_a_person_who_takes_over_first_stops_the_reply_and_one_who_is_second_does_not(): void
    {
        foreach (['person first' => ['skipped', 0], 'worker first' => ['sent', 1]] as $order => [$state, $requests]) {
            $this->meta = $this->fakeMeta();
            $this->meta->knowsPage($this->page, 'fake-token-msg');
            DB::table('jobs')->delete();
            $chatId = $this->replyIsReadyToGo($order);
            $takeOver = fn (): RequestProcess => new RequestProcess($this->a['user'], [
                ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
                ['PATCH', "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chatId}/status", ['status' => 'human']],
            ]);

            $this->whileHolding('conversations', ['id' => $chatId], $order === 'person first' ? [$takeOver, $this->oneJob(...)] : [$this->oneJob(...), $takeOver]);

            $this->assertSame([$state, $requests], [MessageDelivery::query()->latest('id')->first()->state->value, count($this->meta->texts())], $order);
            $this->assertSame('human', Conversation::query()->findOrFail($chatId)->handling_mode);
        }
    }

    /** Both want to write down that the message is there: the worker with its answer, and the echo. */
    public function test_the_answer_and_the_echo_at_the_same_moment_give_one_sent_message(): void
    {
        $chatId = $this->replyIsReadyToGo();
        $this->meta->plan(['do' => 'hold']);
        $worker = $this->oneJob();
        $this->meta->waitForMessages(1);
        $echo = self::page($this->page, $this->echoOf($this->meta->requests('/messages')[0]));
        $identity = (int) Conversation::query()->findOrFail($chatId)->channel_identity_id;

        $this->whileHolding('channel_identities', ['id' => $identity], [
            function () use ($worker): AppProcess {
                $this->meta->release();

                return $worker;
            },
            fn (): AppProcess => AppProcess::webhook($echo, [...self::SERVER, 'QUEUE_CONNECTION' => 'sync']),
        ]);

        $this->assertSame([['sent'], 2], [$this->states(), count($this->lines())]);
        $this->assertCount(1, $this->audit('message.sent'));
    }

    public function test_two_businesses_that_connect_the_same_page_at_the_same_moment_do_not_both_get_it(): void
    {
        $b = $this->seedTenantFixture('second');
        $this->meta->knowsPage('100200300', 'fake-page-token-000001');
        $connect = fn (array $owner): Closure => fn (): RequestProcess => new RequestProcess($owner['user'], [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $owner['tenant']->id]],
            ['POST', "/merchant/shops/{$owner['shop']->id}/channels", ['type' => 'messenger', 'name' => 'Page', 'external_identifier' => '100200300', 'access_token' => 'fake-page-token-000001']],
        ]);

        // A new channel checks that its shop exists. One waits for the first shop, one for the second.
        DB::beginTransaction();
        DB::table('shops')->whereIn('id', [$this->a['shop']->id, $b['shop']->id])->lockForUpdate()->get();
        foreach ([$connect($this->a), $connect($b)] as $number => $start) {
            $this->processes[] = $process = $start();
            $this->waitUntilBlocked($number + 1, $process);
        }
        DB::commit();
        $answers = array_map(static fn (RequestProcess $process): int => $process->answer()['status'], $this->processes);

        $this->assertEqualsCanonicalizing([201, 422], $answers);
        $this->assertSame(1, Channel::query()->where('active_identifier', '100200300')->count());
    }

    public function test_two_schedulers_at_once_hand_out_a_message_once(): void
    {
        $this->replyIsReadyToGo();
        DB::table('jobs')->delete();
        DB::table('message_deliveries')->update(['next_check_at' => now()->subMinute()]);
        $sweep = fn (): AppProcess => AppProcess::artisan(['messages:sweep'], self::SERVER);

        $this->whileHolding('message_deliveries', ['state' => 'pending'], [$sweep, $sweep]);

        $this->assertSame(1, DB::table('jobs')->count());
    }

    /** @return int The chat. Its reply is saved, and the job that sends it waits in the queue. */
    private function replyIsReadyToGo(string $customer = 'ann'): int
    {
        config()->set('queue.default', 'database');
        $this->messenger(self::says($customer, "mid.{$customer}", 'Hello'))->assertOk();
        $this->oneJob()->answer();
        $this->oneJob()->answer();
        $this->assertSame('pending', MessageDelivery::query()->latest('id')->first()->state->value);

        return (int) Conversation::query()->latest('id')->value('id');
    }

    private function oneJob(): AppProcess
    {
        return AppProcess::artisan(['queue:work', '--once', '--sleep=0'], self::SERVER);
    }
}
