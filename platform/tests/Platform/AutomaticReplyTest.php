<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;
use Tests\Support\FakeMeta;
use Tests\Support\ScriptedGateway;

/** When a chat is answered, by what, and what happens when it cannot be. */
class AutomaticReplyTest extends MessagingTestCase
{
    private FakeGemini $gemini;

    private ?ScriptedGateway $scripted = null;

    public function test_three_messages_in_a_row_get_one_reply_that_covers_all_three(): void
    {
        $this->useRealAi();
        $this->useQueueWithQuietTime();
        $this->travelTo('2026-12-28 10:00:00');
        $this->customerWrites(1, 'Hi');
        $this->travel(5)->seconds();
        $this->customerWrites(2, 'Do you have the red one?');
        $this->travel(5)->seconds();
        $this->customerWrites(3, 'In size M');
        $this->travel(5)->seconds();
        $this->work();
        $this->assertSame(0, $this->replies());

        $this->travel(1)->seconds();
        $this->work();

        $this->assertSame(['customer: Hi', 'customer: Do you have the red one?', 'customer: In size M', 'assistant: An answer.'], $this->lines());
        $this->assertSame(1, $this->questionsToTheAi());
        $this->assertSame(
            [['role' => 'user', 'parts' => [['text' => 'Hi'], ['text' => 'Do you have the red one?'], ['text' => 'In size M']]]],
            $this->gemini->requests()[0]['body']['contents'],
        );
        $this->assertSame((int) Message::query()->where('body', 'In size M')->value('id'), (int) Message::query()->where('role', 'assistant')->value('read_through_message_id'));

        // The next question is a turn of its own and does not contain the old ones.
        $this->customerWrites(4, 'And blue?');
        $this->travel(6)->seconds();
        $this->work();
        $this->assertSame(2, $this->replies());
    }

    public function test_a_customer_who_never_stops_writing_is_answered_after_the_longest_wait(): void
    {
        $this->useQueueWithQuietTime();
        $this->travelTo('2026-12-28 10:00:00');
        foreach (range(0, 5) as $number) {
            $this->customerWrites($number, "Line {$number}");
            $this->assertSame(0, $this->replies());
            $this->travel(5)->seconds();
        }

        $this->work();
        $this->assertSame(1, $this->replies());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function settingsThatAnswerNobody(): array
    {
        return [
            'not set' => [['messaging.auto_reply' => null], 'testing'],
            'off' => [['messaging.auto_reply' => 'off'], 'testing'],
            'a typing mistake' => [['messaging.auto_reply' => 'a1'], 'testing'],
            'true' => [['messaging.auto_reply' => true], 'testing'],
            'a fixed text that is empty' => [['messaging.auto_reply' => 'fixed', 'messaging.auto_reply_text' => ' '], 'testing'],
        ];
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('settingsThatAnswerNobody')]
    public function test_without_a_clear_and_safe_setting_nobody_is_answered_and_the_chat_waits_for_a_person(array $settings, string $environment): void
    {
        config()->set($settings);
        $this->app['env'] = $environment;

        $this->messenger(self::says('ann', 'mid.1', 'Hello'))->assertOk();

        $this->assertSame(['customer: Hello'], $this->lines());
        $chat = $this->chat()['conversation'];
        $this->assertSame(['waiting_merchant', 'auto_reply_off', 'ai'], [$chat['inbox_status'], $chat['waiting_reason'], $chat['handling_mode']]);

        // Switched on later, the AI also reads what nobody answered. The waiting ends with the reply.
        config()->set(['messaging.auto_reply' => 'fixed', 'messaging.auto_reply_text' => self::REPLY]);
        $this->messenger(self::says('ann', 'mid.2', 'Anybody?'))->assertOk();
        $chat = $this->chat()['conversation'];
        $this->assertSame([1, 'open', null], [$this->replies(), $chat['inbox_status'], $chat['waiting_reason']]);
    }

    public function test_a_saved_reply_never_claims_to_be_sent(): void
    {
        $this->meta->plan(['do' => 'close'], FakeMeta::refuse(613));
        $this->messenger(self::says('ann', 'mid.1', 'Hello'))->assertOk();
        $this->setChat('human');
        $chatId = Conversation::query()->sole()->id;
        $this->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chatId}/replies", ['body' => 'From a person'])->assertCreated();

        // Facebook did not answer the first request, so nobody knows. The second one it has not even seen.
        $this->assertSame([null, 'unknown', 'failed_retryable'], array_map(static fn (array $m): ?string => $m['delivery']['state'] ?? null, $this->chat()['messages']));
        $this->assertSame([], AuditLog::query()->where('event', 'message.sent')->pluck('event')->all());
        $this->assertSame(1, AuditLog::query()->where('event', 'ai.reply_saved')->count());
    }

    public function test_a_message_that_comes_while_the_reply_is_prepared_makes_it_out_of_date(): void
    {
        $this->useRealAi(function (): void {
            if (Message::query()->where('role', 'customer')->count() === 1) {
                $this->messenger(self::says('ann', 'mid.2', 'Wait, I mean blue'))->assertOk();
            }
        });

        $this->messenger(self::says('ann', 'mid.1', 'Red please'))->assertOk();

        $this->assertSame(['customer: Red please', 'customer: Wait, I mean blue', 'assistant: An answer.'], $this->lines());
        $this->assertSame(2, $this->questionsToTheAi());
    }

    public function test_a_chat_that_was_given_back_is_answered_from_the_next_message_on(): void
    {
        $this->useRealAi();
        $this->messenger(self::says('ann', 'mid.1', 'I want a refund now'))->assertOk();
        $this->assertSame('human', $this->chat()['conversation']['handling_mode']);
        $this->assertNull($this->chat()['conversation']['waiting_reason']);

        $this->setChat('ai');
        $this->messenger(self::says('ann', 'mid.2', 'Thank you'))->assertOk();
        $this->assertSame(['customer: I want a refund now', 'system: Okay, a person from the shop will reply from now on. Please wait a moment.', 'customer: Thank you', 'assistant: An answer.'], $this->lines());
    }

    public function test_a_new_message_in_a_chat_with_a_person_waits_for_that_person(): void
    {
        $this->messenger(self::says('ann', 'mid.1', 'Hello'))->assertOk();
        $this->setChat('human');
        $chatId = Conversation::query()->sole()->id;
        $this->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chatId}/replies", ['body' => 'From a person'])->assertCreated();
        $this->assertSame('waiting_customer', $this->chat()['conversation']['inbox_status']);

        $this->messenger(self::says('ann', 'mid.2', 'Thank you, one more question'))->assertOk();

        $this->assertSame('waiting_merchant', $this->chat()['conversation']['inbox_status']);
        $this->assertSame(1, $this->replies());
    }

    public function test_a_person_who_takes_over_in_the_quiet_time_stops_the_reply(): void
    {
        $this->useQueueWithQuietTime();
        $this->customerWrites(1, 'Hello');
        $this->setChat('human');
        $this->travel(1)->hours();
        $this->work();
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->work();

        $this->assertSame(0, $this->replies());
        $this->assertSame('human', Conversation::query()->sole()->handling_mode);
    }

    public function test_when_every_attempt_fails_the_merchant_sees_the_chat_waiting_with_the_reason(): void
    {
        config()->set(['messaging.auto_reply' => 'ai', 'messaging.max_attempts' => 3]);
        $this->a['source']->update(['authority_mode' => 'internal']);
        $this->giveAiKey($this->a['tenant']->id, $this->a['shop']->id, provider: ScriptedGateway::NAME);
        // Not a failure the AI adapter reports, so the turn itself breaks. It holds the customer's words.
        $gateway = ScriptedGateway::install(static fn (): never => throw new \LogicException('Broken at: My phone is 01711000009'));
        Log::spy();

        $this->messenger(self::says('ann', 'mid.1', 'My phone is 01711000009'))->assertOk();
        $this->assertCount(1, $gateway->requests);
        foreach ([1, 2, 3] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->runDueCommands();
        }

        $this->assertCount(3, $gateway->requests);
        $chat = $this->chat()['conversation'];
        $this->assertSame(['waiting_merchant', 'reply_failed', 'ai', 0], [$chat['inbox_status'], $chat['waiting_reason'], $chat['handling_mode'], $this->replies()]);
        Log::shouldNotHaveReceived('error', fn (string $message, array $context = []): bool => str_contains($message.print_r($context['exception'] ?? '', true), '01711000009'));
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Preparing a reply for conversation') && str_contains($message, 'LogicException'));
    }

    public function test_the_scheduler_finishes_events_and_replies_whose_jobs_were_lost(): void
    {
        $this->useQueueWithQuietTime();
        $this->travelTo('2026-12-28 10:00:00');
        $this->customerWrites(1, 'Hello', work: false);
        DB::table('jobs')->delete();
        $this->travel(59)->seconds();
        $this->runDueCommands();
        $this->assertSame(0, DB::table('jobs')->count());

        $this->travel(2)->seconds();
        $this->runDueCommands();
        // A second run at the same time finds nothing: the event is in the queue already.
        $this->runDueCommands();
        $this->assertSame(1, DB::table('jobs')->count());
        $this->work();
        $this->assertSame(['customer: Hello'], $this->lines());

        // Now the job of the reply is lost.
        DB::table('jobs')->delete();
        $this->travel(67)->seconds();
        $this->runDueCommands();
        $this->runDueCommands();
        $this->assertSame(1, DB::table('jobs')->count());
        $this->work();
        $this->assertSame(1, $this->replies());

        // Nothing is left to do.
        $this->travel(1)->hours();
        $this->runDueCommands();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_an_event_that_fails_every_time_ends_and_the_merchant_sees_it(): void
    {
        config()->set(['queue.default' => 'database', 'messaging.max_attempts' => 3]);
        $this->messenger(self::says('ann', 'mid.1', 'Hello'))->assertOk();
        DB::table('webhook_events')->update(['encrypted_content' => 'not readable']);
        config()->set('queue.default', 'sync');
        foreach ([2, 3, 5, 6] as $minutes) {
            $this->assertSame(0, $this->inbox()['unprocessed_messages']);
            $this->travel($minutes)->minutes();
            $this->runDueCommands();
            if (WebhookEvent::query()->sole()->status === WebhookEvent::FAILED_PERMANENT) {
                break;
            }
        }

        $event = WebhookEvent::query()->sole();
        $this->assertSame([WebhookEvent::FAILED_PERMANENT, 3, null], [$event->status, $event->attempts, $event->next_attempt_at]);
        $this->assertSame(1, $this->inbox()['unprocessed_messages']);
        $this->assertSame(1, AuditLog::query()->where('event', 'webhook.event_failed')->count());
    }

    public function test_the_scheduler_runs_the_sweep_every_minute_and_the_erasure_every_night(): void
    {
        $scheduled = [];
        foreach (Schedule::events() as $event) {
            $scheduled[(string) preg_replace('/^.*artisan[\'"]? /', '', (string) $event->command)] = $event->expression;
        }

        $this->assertSame(['messages:sweep' => '* * * * *', 'messages:erase-content' => '17 3 * * *', 'catalog:erase-imports' => '0 * * * *'], $scheduled);
    }

    private function useRealAi(?callable $whileAnswering = null): void
    {
        config()->set('messaging.auto_reply', 'ai');
        $this->a['source']->update(['authority_mode' => 'internal']);
        $this->giveAiKey($this->a['tenant']->id, $this->a['shop']->id);
        $this->gemini = $this->fakeGemini();
        $this->gemini->plan(FakeGemini::reply('An answer.') + ['repeat' => true]);
        if ($whileAnswering !== null) {
            // Something happens while the AI is answering: only a provider inside this process can do that.
            $this->giveAiKey($this->a['tenant']->id, $this->a['shop']->id, provider: ScriptedGateway::NAME);
            $this->scripted = ScriptedGateway::install(static function () use ($whileAnswering): AiAnswer {
                $whileAnswering();

                return AiAnswer::reply(['topic' => 'other', 'text' => 'An answer.']);
            });
        }
    }

    private function questionsToTheAi(): int
    {
        return $this->scripted === null ? count($this->gemini->requests()) : count($this->scripted->requests);
    }

    private function useQueueWithQuietTime(): void
    {
        config()->set(['queue.default' => 'database', 'messaging.quiet_seconds' => 6, 'messaging.max_wait_seconds' => 30]);
    }

    private function customerWrites(int $number, string $text, bool $work = true): void
    {
        $this->messenger(self::says('ann', "mid.{$number}", $text))->assertOk();
        if ($work) {
            $this->work();
        }
    }
}
