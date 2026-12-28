<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMeta;

/** What Meta reports about messages of the page: echoes, what arrived, what was read. */
class ChannelReportsTest extends MessagingTestCase
{
    public function test_an_echo_of_our_own_message_adds_nothing(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $echo = $this->echoOf($this->meta->requests('/messages')[0]);
        $this->messenger($echo, $echo)->assertOk()->assertJsonPath('saved', 1)->assertJsonPath('duplicates', 1);

        $this->assertSame(['customer: Hello', 'assistant: '.self::REPLY], $this->lines());
        $this->assertSame([['sent'], 1, 'open'], [$this->states(), count($this->audit('message.sent')), $this->summary()[1]]);
    }

    /** An echo without what we sent along still carries the ID that Meta gave to the message. */
    public function test_an_echo_without_our_reference_is_known_by_its_id(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->messenger($this->echoOf($this->meta->requests('/messages')[0], ['metadata' => null]))->assertOk();

        $this->assertSame(2, Message::query()->count());
    }

    public function test_an_echo_that_comes_before_the_answer_to_our_request_gives_no_second_message(): void
    {
        config()->set('messaging.max_attempts', 1);
        foreach (['ann' => [], 'bob' => ['metadata' => null]] as $customer => $change) {
            // While the request runs: its echo, once with our reference and once with nothing we could know it by.
            $this->whenMetaIsAsked(fn (array $request) => $this->messenger($this->echoOf($request, $change))->assertOk());
            $this->messenger(self::says($customer, "mid.{$customer}"))->assertOk();
            $this->timePasses();
        }

        $this->assertSame([4, ['sent', 'sent']], [Message::query()->count(), $this->states()]);
        $this->assertSame([], WebhookEvent::query()->where('status', '!=', 'processed')->pluck('kind')->all());
        $this->assertCount(2, $this->audit('message.sent'));
    }

    public function test_an_echo_settles_a_message_whose_answer_never_came(): void
    {
        $this->meta->plan(['do' => 'close']);
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->assertSame(['unknown'], $this->states());

        $this->messenger($this->echoOf($this->meta->requests('/messages')[0]))->assertOk();
        $this->timePasses();
        $this->assertSame([['sent'], 1, ['ai', 'open', null]], [$this->states(), count($this->meta->texts()), $this->summary()]);
    }

    public function test_an_answer_on_facebook_is_shown_and_ends_the_waiting_but_the_ai_stays_on(): void
    {
        config()->set(['queue.default' => 'database', 'messaging.quiet_seconds' => 6]);
        $this->travelTo('2026-12-28 10:00:00');
        $this->messenger(self::says('ann', 'mid.1', 'Is it open?'))->assertOk();
        $this->work();
        $this->travel(2)->seconds();
        $this->messenger(self::answersOnFacebook('ann', 'm_fb_1', 'Yes, until 9.'))->assertOk();
        $this->work();
        $this->travel(10)->seconds();
        $this->work();

        $this->assertSame(['customer: Is it open?', 'merchant: Yes, until 9.'], $this->lines());
        $this->assertSame([[null, 'Sent'], ['ai', 'waiting_customer', null], []], [$this->labels(), $this->summary(), $this->meta->texts()]);

        $this->messenger(self::says('ann', 'mid.2', 'And tomorrow?'))->assertOk();
        $this->work();
        $this->travel(10)->seconds();
        $this->work();
        $this->assertSame([self::REPLY], $this->meta->texts());
    }

    public function test_an_answer_on_facebook_replaces_an_automatic_reply_that_waits(): void
    {
        $this->meta->plan(FakeMeta::refuse(613));
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->messenger(self::answersOnFacebook('ann', 'm_fb_1'))->assertOk();
        // Shown at once, not only when the next attempt is due.
        $this->assertSame(['skipped', 'sent'], $this->states());
        $this->timePasses();

        $this->assertSame([['skipped', 'sent'], 1], [$this->states(), count($this->meta->texts())]);
        $this->assertSame('Not sent: a person answered first', $this->labels()[1]);
    }

    /** The echo is late: it answers the first question, not the one that came after it. */
    public function test_a_late_echo_does_not_stop_the_reply_to_a_newer_question(): void
    {
        config()->set(['queue.default' => 'database', 'messaging.quiet_seconds' => 6]);
        $this->travelTo('2026-12-28 10:00:00');
        $answeredAt = now()->addSeconds(2)->getTimestampMs();
        $this->messenger(self::says('ann', 'mid.1', 'Is it open?'))->assertOk();
        $this->work();
        $this->travel(4)->seconds();
        $this->messenger(self::says('ann', 'mid.2', 'And tomorrow?'))->assertOk();
        $this->messenger(self::answersOnFacebook('ann', 'm_fb_1', 'Yes.', $answeredAt))->assertOk();
        $this->work();
        $this->travel(10)->seconds();
        $this->work();

        $this->assertSame([self::REPLY], $this->meta->texts());
        $this->assertSame(['customer: Is it open?', 'merchant: Yes.', 'customer: And tomorrow?', 'assistant: '.self::REPLY], $this->lines());
    }

    public function test_an_answer_on_facebook_counts_as_the_first_answer_of_the_team(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('human');
        $this->messenger(self::answersOnFacebook('ann', 'm_fb_1'))->assertOk();

        $this->assertNotNull(HandoffEpisode::query()->sole()->first_human_reply_at);
        $this->assertSame(['human', 'waiting_customer', null], $this->summary());
    }

    public function test_a_page_that_writes_first_starts_a_chat_and_a_closed_chat_stays_closed(): void
    {
        $this->messenger(self::answersOnFacebook('new', 'm_fb_1', 'Your parcel is here.'))->assertOk();
        $this->assertSame(['merchant: Your parcel is here.'], $this->lines());

        $this->setChat('closed');
        $this->messenger(self::answersOnFacebook('new', 'm_fb_2', 'Bye.'))->assertOk();
        $this->assertSame([1, 'closed'], [Conversation::query()->count(), $this->summary()[1]]);
    }

    public function test_reports_in_any_order_never_take_a_state_back(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        [$request] = $this->meta->requests('/messages');
        $sentAt = MessageDelivery::query()->sole()->sent_at_ms;

        $this->messenger(self::reports('ann', 'delivery', $sentAt - 1))->assertOk();
        $this->assertSame([null, 'Sent'], $this->labels());
        $this->messenger(self::reports('ann', 'read', $sentAt + 1))->assertOk();
        $this->assertSame([null, 'Read'], $this->labels());
        $this->messenger(self::reports('ann', 'delivery', $sentAt + 2, [$request['message_id']]))->assertOk();
        $this->messenger($this->echoOf($request))->assertOk();
        $this->assertSame([null, 'Read'], $this->labels());
        $this->assertCount(1, $this->audit('message.sent'));
    }

    /** The customer is faster than the answer to our own request. */
    public function test_a_report_that_comes_before_the_answer_is_remembered(): void
    {
        // The older report comes last and does not take the newer one back.
        $this->whenMetaIsAsked(fn () => $this->messenger(self::reports('ann', 'read', now()->addMinute()->getTimestampMs()), self::reports('ann', 'read', 1))->assertOk());
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();

        $this->assertSame(['read'], $this->states());
    }

    public function test_a_delivery_report_names_messages_or_only_a_moment(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->messenger(self::says('bob', 'mid.2'))->assertOk();
        [$ann, $bob] = $this->meta->requests('/messages');

        $this->messenger(self::reports('ann', 'delivery', 1, [$ann['message_id'], $bob['message_id']]))->assertOk();
        $this->assertSame(['delivered', 'sent'], $this->states());
        $this->messenger(self::reports('bob', 'delivery', now()->addMinute()->getTimestampMs()))->assertOk();
        $this->assertSame(['delivered', 'delivered'], $this->states());
    }

    /** A report proves nothing about a message that Meta may never have taken. */
    public function test_a_report_does_not_settle_an_unknown_message(): void
    {
        $this->meta->plan(['do' => 'close']);
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->messenger(self::reports('ann', 'read', now()->addMinute()->getTimestampMs()))->assertOk();

        $this->assertSame(['unknown'], $this->states());
    }

    public function test_reports_about_a_stranger_or_from_another_page_change_nothing(): void
    {
        $b = $this->seedTenantFixture('other');
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        [$request] = $this->meta->requests('/messages');
        $this->meta->plan(['do' => 'close']);
        $this->messenger(self::says('bob', 'mid.2'))->assertOk();
        $unknown = $this->meta->requests('/messages')[1];

        $this->messenger(self::reports('stranger', 'read', now()->addMinute()->getTimestampMs(), [$request['message_id']]))->assertOk();
        $this->webhook('messenger', self::page($b['channel']->external_identifier, $this->echoOf($unknown), self::reports('ann', 'read', now()->addMinute()->getTimestampMs(), [$request['message_id']])))->assertOk();

        $this->assertSame(['sent', 'unknown'], array_slice($this->states(), 0, 2));
        $this->assertSame(2, MessageDelivery::query()->where('tenant_id', $this->a['tenant']->id)->count());
    }

    /** @param  callable(array<string, mixed>): mixed  $react  Runs after Meta has the request and before we have its answer. */
    private function whenMetaIsAsked(callable $react): void
    {
        $done = false;
        Http::globalResponseMiddleware(function ($response) use ($react, &$done) {
            if (! $done && str_contains((string) $response->getBody(), 'message_id')) {
                $done = true;
                $requests = $this->meta->requests('/messages');
                $react(end($requests));
            }

            return $response;
        });
    }

    /** @param  list<string>  $mids @return array<string, mixed> */
    private static function reports(string $customer, string $kind, int $throughMs, array $mids = []): array
    {
        return ['sender' => ['id' => $customer], 'recipient' => ['id' => 'page'], 'timestamp' => $throughMs, $kind => ['watermark' => $throughMs] + ($mids === [] ? [] : ['mids' => $mids])];
    }

    /** @return array<string, mixed> The page inbox of Facebook sends no reference of ours. */
    private static function answersOnFacebook(string $customer, string $mid, string $text = 'We are here.', ?int $atMs = null): array
    {
        return ['sender' => ['id' => 'page'], 'recipient' => ['id' => $customer], 'timestamp' => $atMs ?? now()->getTimestampMs(),
            'message' => ['mid' => $mid, 'text' => $text, 'is_echo' => true, 'app_id' => 26390203743090]];
    }
}
