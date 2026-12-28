<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/** Two processes handle messages at the same moment. See HoldsLocks. */
class SameMomentMessageTest extends MessagingTestCase
{
    use HoldsLocks;

    private const SERVER = ['AUTO_REPLY' => 'fixed', 'AUTO_REPLY_TEXT' => self::REPLY, 'AUTO_REPLY_QUIET_SECONDS' => '0'];

    public function test_the_same_webhook_twice_at_the_same_moment_gives_one_message_and_one_reply(): void
    {
        $webhook = self::page($this->page, self::says('ann', 'mid.1', 'Hello'));
        $send = fn () => AppProcess::webhook($webhook, self::SERVER);

        // Saving an event checks that its channel exists, which waits for this row.
        $answers = $this->whileHolding('channels', ['id' => $this->a['channel']->id, 'tenant_id' => $this->a['tenant']->id], [$send, $send], 'uq_ch_id_tenant');

        $this->assertSame([200, 200], array_column($answers, 'status'), (string) json_encode($answers));
        $this->assertSame(1, WebhookEvent::query()->count());
        $this->assertSame(['customer: Hello', 'assistant: '.self::REPLY], $this->lines());
        $this->assertSame(1, $this->inbox()['meta']['total']);
        $this->assertSame([self::REPLY], $this->meta->texts());
    }

    public function test_two_first_messages_of_a_new_customer_give_one_identity_and_one_chat(): void
    {
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'One'), self::says('ann', 'mid.2', 'Two'));

        $this->whileHolding('channels', ['id' => $this->a['channel']->id, 'tenant_id' => $this->a['tenant']->id], [$this->oneJob(...), $this->oneJob(...)], 'uq_ch_id_tenant');

        $this->assertBothInOneNewChat();
    }

    public function test_two_messages_after_the_chat_was_closed_give_one_new_chat(): void
    {
        $this->messenger(self::says('ann', 'mid.0', 'Earlier'))->assertOk();
        $this->setChat('closed');
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'One'), self::says('ann', 'mid.2', 'Two'));

        // The customer is known. Only starting a chat checks that the shop exists, which waits for this row.
        $this->whileHolding('shops', ['id' => $this->a['shop']->id, 'tenant_id' => $this->a['tenant']->id], [$this->oneJob(...), $this->oneJob(...)], 'uq_shops_id_tenant');

        $this->assertSame(1, Conversation::query()->where('inbox_status', 'closed')->count());
        $this->assertBothInOneNewChat();
    }

    public function test_a_message_that_comes_while_the_chat_is_being_closed_starts_a_new_chat(): void
    {
        $this->messenger(self::says('ann', 'mid.0', 'Earlier'))->assertOk();
        $chat = Conversation::query()->sole();
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'One'), self::says('ann', 'mid.2', 'Two'));
        $close = fn (): RequestProcess => new RequestProcess($this->a['user'], [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            ['PATCH', "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chat->id}/status", ['status' => 'closed']],
        ]);

        // The worker has already chosen the open chat when it waits behind the person who closes it.
        $answers = $this->whileHolding('conversations', ['id' => $chat->id], [$close, $this->oneJob(...)]);
        $this->assertSame(200, $answers[0]['status'], $answers[0]['body']);
        $this->assertSame('closed', $chat->fresh()->inbox_status);

        $this->assertBothInOneNewChat();
    }

    public function test_two_workers_with_the_same_chat_prepare_one_reply(): void
    {
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'Hello'));
        $this->oneJob()->answer();
        $chat = Conversation::query()->sole();
        $this->sameJobTwice();

        $this->whileHolding('conversations', ['id' => $chat->id], [$this->oneJob(...), $this->oneJob(...)]);

        $this->assertSame(['customer: Hello', 'assistant: '.self::REPLY], $this->lines());
    }

    public function test_two_workers_with_the_same_event_save_one_message(): void
    {
        $this->messenger(self::says('ann', 'mid.0', 'Earlier'))->assertOk();
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'Hello'));
        $this->sameJobTwice();

        // Both have started an attempt when they wait for the tenant, so both saw the event unfinished.
        $this->whileHolding('tenants', ['id' => $this->a['tenant']->id], [$this->oneJob(...), $this->oneJob(...)]);
        $this->assertSame(2, WebhookEvent::query()->where('external_event_id', 'mid.1')->value('attempts'));

        $this->work();
        $this->assertSame(['customer: Earlier', 'assistant: '.self::REPLY, 'customer: Hello', 'assistant: '.self::REPLY], $this->lines());
    }

    public function test_a_chat_that_one_worker_is_answering_is_left_alone_by_the_other(): void
    {
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'Hello'));
        $this->oneJob()->answer();
        $this->sameJobTwice();
        $chat = Conversation::query()->sole();

        // Whoever takes the turn dies right after, so the number of dead workers is the number that took it.
        $worker = fn (): AppProcess => $this->oneJob('claim saved');
        $workers = $this->startedWhileHolding('conversations', ['id' => $chat->id], [$worker, $worker], null);

        $this->assertCount(1, array_filter($workers, static fn (AppProcess $worker): bool => $worker->wasKilled()));
        $this->assertSame(1, (int) $chat->fresh()->turn_attempts);
    }

    public function test_two_schedulers_at_once_hand_out_each_event_and_each_reply_once(): void
    {
        $this->saveWithoutProcessing(self::says('ann', 'mid.1', 'Hello'), self::says('bob', 'mid.2', 'Hello'));
        $this->oneJob()->answer();
        DB::table('jobs')->delete();
        DB::table('webhook_events')->where('status', 'received')->update(['next_attempt_at' => now()->subMinute()]);
        DB::table('conversations')->update(['turn_next_check_at' => now()->subMinute()]);
        $sweep = fn () => AppProcess::artisan(['messages:sweep'], [...self::SERVER, 'QUEUE_CONNECTION' => 'database']);

        $this->whileHolding('webhook_events', ['status' => 'received'], [$sweep, $sweep]);
        $this->assertSame(2, DB::table('jobs')->count());

        DB::table('jobs')->delete();
        DB::table('conversations')->update(['turn_next_check_at' => now()->subMinute()]);
        $this->whileHolding('conversations', ['inbox_status' => 'open'], [$sweep, $sweep]);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    private function assertBothInOneNewChat(): void
    {
        $this->assertSame(1, ChannelIdentity::query()->where('external_user_id', 'ann')->count());
        $chat = Conversation::query()->where('inbox_status', '!=', 'closed')->sole();
        $this->work();
        $lines = $this->lines((int) $chat->id);
        $this->assertEqualsCanonicalizing(['customer: One', 'customer: Two'], array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'customer'))));
    }

    /** @param  array<string, mixed>  ...$events */
    private function saveWithoutProcessing(array ...$events): void
    {
        config()->set('queue.default', 'database');
        $this->messenger(...$events)->assertOk();
        config()->set('queue.default', 'sync');
    }

    private function sameJobTwice(): void
    {
        DB::table('jobs')->insert([...(array) DB::table('jobs')->sole(), 'id' => null]);
    }

    private function oneJob(?string $dieAt = null): AppProcess
    {
        return AppProcess::artisan(['queue:work', '--once', '--sleep=0'], [...self::SERVER, 'QUEUE_CONNECTION' => 'database'], $dieAt);
    }
}
