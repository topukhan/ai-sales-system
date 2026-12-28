<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Conversations\Jobs\ProcessHandoffTimeoutJob;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Contracts\ChannelSender;
use App\Domain\Channels\Sending\OutgoingMessage;
use App\Domain\Channels\Sending\SendResult;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\MessageDelivery;
use ArrayObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;

/** From a signed webhook or a reply of the team to the request that reaches Meta, and what the merchant sees of it. */
class SendingTest extends MessagingTestCase
{
    public function test_a_message_gets_one_reply_at_the_right_customer_with_the_token_of_the_page(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();

        [$request] = $this->meta->requests('/messages');
        $this->assertSame([1, 'POST', "{$this->page}/messages", 'fake-token-msg'], [count($this->meta->requests()), $request['method'], $request['path'], $request['token']]);
        $this->assertSame(['id' => 'ann'], $request['body']['recipient']);
        $this->assertSame(['RESPONSE', self::REPLY], [$request['body']['messaging_type'], $request['body']['message']['text']]);
        $delivery = MessageDelivery::query()->sole();
        $this->assertSame([$delivery->reference, $request['message_id']], [$request['body']['message']['metadata'], $delivery->provider_message_id]);
        $this->assertSame([$delivery->message_id, $request['message_id']], array_values(array_intersect_key($this->audit('message.sent')[0], ['message_id' => 1, 'provider_message_id' => 1])));
        $this->assertSame([null, 'Sent'], $this->labels());
    }

    public function test_a_repeated_webhook_and_three_messages_in_a_row_are_answered_once(): void
    {
        config()->set(['queue.default' => 'database', 'messaging.quiet_seconds' => 6]);
        $this->travelTo('2026-12-28 10:00:00');
        foreach (['mid.1', 'mid.2', 'mid.3', 'mid.1'] as $mid) {
            $this->messenger(self::says('ann', $mid, "Text of {$mid}", atMs: 1_798_452_000_000));
        }
        $this->travel(7)->seconds();
        $this->work();
        $this->messenger(self::says('ann', 'mid.3', 'Text of mid.3', atMs: 1_798_452_000_000));
        $this->travel(7)->seconds();
        $this->work();

        $this->assertSame([self::REPLY], $this->meta->texts());
    }

    /** @return array<string, array{array<string, mixed>, string, string}> The answer of Meta, the state, and words of the label. */
    public static function clearRefusals(): array
    {
        return [
            'person not available' => [FakeMeta::refuse(551), 'failed_permanent', 'This person cannot get messages from the page right now. (Meta error 551)'],
            'app in development mode' => [FakeMeta::refuse(200, 2018028, 403), 'failed_permanent', 'only people with a role in the app can get messages. (Meta error 200/2018028)'],
            'window over, says Meta' => [FakeMeta::refuse(10, 2018278, 403), 'failed_permanent', 'More than 24 hours have passed since the customer wrote. (Meta error 10/2018278)'],
            'a number nobody knows' => [FakeMeta::refuse(987654), 'failed_permanent', '(Meta error 987654)'],
            'no reason at all' => [['do' => 'say', 'status' => 404, 'body' => '<html>'], 'failed_permanent', 'Meta answered with HTTP 404 and no reason.'],
        ];
    }

    /** @param  array<string, mixed>  $answer */
    #[DataProvider('clearRefusals')]
    public function test_a_clear_refusal_is_final_and_the_merchant_sees_the_reason(array $answer, string $state, string $words): void
    {
        $this->meta->plan($answer);
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->timePasses();

        $this->assertCount(1, $this->meta->texts());
        $this->assertSame([$state], $this->states());
        $this->assertStringContainsString($words, (string) $this->labels()[1]);
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_failed'], $this->summary());
        $this->assertSame([], $this->audit('message.sent'));
        $this->assertCount(1, $this->audit('message.send_failed'));
    }

    /** @return array<string, array{array<string, mixed>|null}> Null: nothing listens where Meta should be. */
    public static function refusalsForNow(): array
    {
        return [
            'too many requests' => [FakeMeta::refuse(613)],
            'too many requests, without a number' => [['do' => 'say', 'status' => 429, 'body' => '']],
            'a connection that is refused' => [null],
        ];
    }

    /** @param  array<string, mixed>|null  $answer */
    #[DataProvider('refusalsForNow')]
    public function test_a_refusal_for_now_is_tried_again_and_reaches_the_customer_once(?array $answer): void
    {
        $answer === null ? config()->set('meta.test_url', 'http://127.0.0.1:1') : $this->meta->plan($answer);
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->assertSame(['failed_retryable'], $this->states());
        $this->assertStringStartsWith('Not sent yet. It is tried again.', (string) $this->labels()[1]);

        config()->set('meta.test_url', $this->meta->url);
        // Not before its time.
        $this->travel(30)->seconds();
        $this->artisan('messages:sweep');
        $this->assertSame(['failed_retryable'], $this->states());

        $this->timePasses();
        $this->assertSame(['sent'], $this->states());
        $this->assertCount($answer === null ? 1 : 2, $this->meta->texts());
    }

    public function test_refusals_for_now_end_after_the_last_attempt(): void
    {
        config()->set('messaging.max_attempts', 2);
        $this->meta->plan(FakeMeta::refuse(4), FakeMeta::refuse(4));
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->timePasses(10);

        $this->assertCount(2, $this->meta->texts());
        $this->assertSame([['failed_permanent'], ['ai', 'waiting_merchant', 'delivery_failed']], [$this->states(), $this->summary()]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unclearAnswers(): array
    {
        return [
            'no answer in time' => [['do' => 'hang']],
            'the connection is closed' => [['do' => 'close']],
            'yes without an ID' => [['do' => 'say', 'status' => 200, 'body' => '{}']],
            'an error of a server in between' => [['do' => 'say', 'status' => 502, 'body' => '<html>Bad gateway</html>']],
            'an internal error of Meta' => [FakeMeta::refuse(2, null, 500)],
            'an internal error with a number nobody knows' => [FakeMeta::refuse(987654, null, 503)],
        ];
    }

    /** @param  array<string, mixed>  $answer */
    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_is_never_sent_again_and_the_next_message_goes_out(array $answer): void
    {
        config()->set('messaging.meta_timeout_seconds', 2);
        $this->meta->plan($answer);
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->assertSame(['unknown'], $this->states());
        $this->assertNull($this->summary()[2]);

        $this->timePasses(10);
        $this->assertSame([['unknown'], ['ai', 'waiting_merchant', 'delivery_unknown']], [$this->states(), $this->summary()]);
        $this->assertStringContainsString('Nobody knows if this arrived.', (string) $this->labels()[1]);
        $this->assertSame([[], 1], [$this->audit('message.sent'), count($this->meta->texts())]);

        $this->setChat('human');
        $this->replyAsPerson('From a person');
        $this->assertSame([self::REPLY, 'From a person'], $this->meta->texts());
        $this->assertSame(['unknown', 'sent'], $this->states());
    }

    public function test_messages_of_one_chat_go_out_in_their_order(): void
    {
        $this->replyWaits();
        $this->setChat('human');
        $this->meta->plan(FakeMeta::refuse(613));
        $this->replyAsPerson('First');
        $this->travel(40)->seconds();
        $this->replyAsPerson('Second');
        // The first one has to wait, so the second one waits behind it.
        $this->assertSame([self::REPLY, 'First'], $this->meta->texts());

        // Only the first one is due for the scheduler. The second one follows it at once.
        $this->travel(25)->seconds();
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->assertSame([self::REPLY, 'First', 'First', 'Second'], $this->meta->texts());
        $this->assertSame(['skipped', 'sent', 'sent'], $this->states());
    }

    public function test_a_chat_after_a_closed_one_gets_its_reply(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('closed');
        $this->messenger(self::says('ann', 'mid.2'))->assertOk();

        $this->assertSame([2, [self::REPLY, self::REPLY]], [Conversation::query()->count(), $this->meta->texts()]);
    }

    public function test_the_apology_of_a_late_team_is_sent_once(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('human');
        HandoffEpisode::query()->sole()->update(['timeout_at' => now()->subMinute()]);
        foreach (range(1, 2) as $_) {
            ProcessHandoffTimeoutJob::dispatchSync($this->a['tenant']->id, $this->a['shop']->id, (int) HandoffEpisode::query()->sole()->id, 'test');
        }

        $this->assertCount(2, $this->meta->texts());
        $this->assertSame(['ai', 'system'], MessageDelivery::query()->orderBy('id')->toBase()->pluck('origin')->all());
        $this->assertSame(['sent', 'sent'], $this->states());
    }

    /** A lock that is held while Meta thinks would stop everything else in the chat. */
    public function test_no_transaction_is_open_during_the_request(): void
    {
        $levels = new ArrayObject;
        $this->app->bind(ChannelSender::class, fn (): ChannelSender => new class($levels) implements ChannelSender
        {
            public function __construct(private ArrayObject $levels) {}

            public function send(OutgoingMessage $message): SendResult
            {
                $this->levels[] = [DB::transactionLevel(), MessageDelivery::query()->sole()->state->value];

                return SendResult::accepted('m_1');
            }
        });
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();

        $this->assertSame([[0, 'sending']], $levels->getArrayCopy());
    }

    public function test_neither_the_token_nor_the_text_is_in_a_log_or_a_job(): void
    {
        $log = storage_path('framework/testing/sending-'.getmypid().'.log');
        config()->set(['logging.channels.sending' => ['driver' => 'single', 'path' => $log], 'queue.default' => 'database']);
        Log::setDefaultDriver('sending');

        try {
            $this->meta->plan(FakeMeta::refuse(551), ['do' => 'close'], FakeMeta::refuse(190, 463, 401));
            foreach (['ann', 'bob', 'cid'] as $customer) {
                $this->messenger(self::says($customer, "mid.{$customer}", 'A private question'))->assertOk();
            }
            $texts = [(string) json_encode(DB::table('jobs')->get())];
            $this->work();
            $texts = [...$texts, (string) json_encode(DB::table('failed_jobs')->get()), (string) file_get_contents($log), (string) json_encode(AuditLog::query()->get())];

            $this->assertSame([3, 3], [count($this->meta->texts()), substr_count($texts[2], 'A message was not accepted by Messenger.')]);
            foreach ($texts as $text) {
                foreach (['fake-token-msg', self::REPLY, 'A private question', 'Refused:'] as $secret) {
                    $this->assertStringNotContainsString($secret, $text);
                }
            }
        } finally {
            is_file($log) && unlink($log);
        }
    }
}
