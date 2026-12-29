<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\MessageDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;

/** What the customer gets when a chat goes to a person: one notice, and one apology when nobody answers in time. */
class HandoffMessagesTest extends MessagingTestCase
{
    private const NOTICE = 'Okay, a person from our team will reply from now on. Please wait a moment.';

    private const APOLOGY = 'Sorry for the wait. Our team has your message and will reply as soon as possible.';

    /** @return array<string, array{string, string, string}> What the customer wrote, how the notice begins, and why. */
    public static function languages(): array
    {
        return [
            'English' => ['What is your refund policy?', self::NOTICE, 'policy_missing'],
            'Bangla' => ['প্রোডাক্ট খারাপ, refund চাই', 'ঠিক আছে, আমাদের টিমের একজন মানুষ', 'complaint'],
            'Bangla in Latin letters' => ['refund lagbe bhai', 'Thik ache, amader team er ekjon manush', 'refund_ambiguous'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Without a key a new chat starts with a person and gets no notice (AiTurnTest).
        $this->giveAiKey($this->a['tenant']->id, $this->a['shop']->id);
    }

    #[DataProvider('languages')]
    public function test_a_chat_that_the_ai_hands_over_gets_one_notice_in_the_language_of_the_customer(string $text, string $notice, string $reason): void
    {
        config()->set('messaging.auto_reply', 'ai');
        $this->messenger(self::says('ann', 'mid.1', $text))->assertOk();
        // Whatever comes later, this handover has its notice.
        $this->messenger(self::says('ann', 'mid.1', $text))->assertOk();
        $this->messenger(self::says('ann', 'mid.2', 'Hello?'))->assertOk();
        $this->timePasses();

        $this->assertCount(1, $this->meta->texts());
        $this->assertStringStartsWith($notice, $this->meta->texts()[0]);
        $this->assertSame([['sent'], ['human', 'waiting_merchant', null]], [$this->states(), $this->summary()]);
        $this->assertSame('system', $this->chat()['messages'][1]['role']);
        $this->assertSame($reason, $this->chat()['conversation']['handoff_reason']);
    }

    public function test_every_handover_has_a_notice_of_its_own(): void
    {
        config()->set('messaging.auto_reply', 'ai');
        $this->messenger(self::says('ann', 'mid.1', 'refund'))->assertOk();
        $this->setChat('ai');
        $this->messenger(self::says('ann', 'mid.2', 'refund'))->assertOk();

        $this->assertSame([self::NOTICE, self::NOTICE], $this->meta->texts());
        $this->assertSame(2, HandoffEpisode::query()->count());
    }

    /** Somebody who takes a chat over is about to write. Announcing them would be an automatic message nobody switched on. */
    public function test_a_person_who_takes_a_chat_over_is_not_announced(): void
    {
        config()->set('messaging.auto_reply', 'off');
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('human');
        $this->timePasses();

        $this->assertSame([], $this->meta->texts());
        $this->assertSame('manual_takeover', $this->chat()['conversation']['handoff_reason']);
    }

    public function test_nobody_answers_in_time_so_the_customer_gets_one_apology_and_the_chat_stays_with_people(): void
    {
        $this->nobodyAnswersFor(10);
        $this->assertSame('pending', $this->apologyStatus());

        $this->travel(9)->minutes();
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->assertSame([self::REPLY], $this->meta->texts());

        $this->timePasses();
        $this->assertSame([self::REPLY, self::APOLOGY], $this->meta->texts());
        $this->assertSame([['sent', 'sent'], ['human', 'waiting_merchant', null], 'apology_sent'], [$this->states(), $this->summary(), $this->apologyStatus()]);
        $this->assertNotNull(HandoffEpisode::query()->sole()->apology_sent_at);
        $this->assertCount(1, $this->audit('handoff.apology_sent'));
    }

    /** The time limit of the shop does not count then. The reviewer decided it on 2026-12-29. */
    public function test_with_automatic_replies_off_there_is_no_apology_and_the_merchant_sees_why(): void
    {
        config()->set('messaging.auto_reply', 'off');
        $this->nobodyAnswersFor(10);
        $this->travel(11)->minutes();
        $this->timePasses();

        $this->assertSame([], $this->meta->texts());
        $this->assertSame([['skipped'], 'apology_not_sent'], [$this->states(), $this->apologyStatus()]);
        $this->assertSame('auto_reply_off', MessageDelivery::query()->sole()->reason);

        config()->set('messaging.auto_reply', 'fixed');
        $this->timePasses();
        $this->assertSame([], $this->meta->texts());
    }

    public function test_a_waiting_apology_is_not_sent_after_automatic_replies_were_switched_off(): void
    {
        $this->nobodyAnswersFor(10);
        $this->travel(11)->minutes();
        $this->meta->plan(FakeMeta::refuse(613));
        $this->artisan('messages:sweep')->assertSuccessful();
        config()->set('messaging.auto_reply', 'off');
        $this->timePasses();

        $this->assertSame([['sent', 'skipped'], 2], [$this->states(), count($this->meta->texts())]);
    }

    public function test_without_a_time_limit_there_is_no_apology(): void
    {
        $this->nobodyAnswersFor(null);
        $this->travel(5)->hours();
        $this->timePasses();

        $this->assertSame([[self::REPLY], 'disabled'], [$this->meta->texts(), $this->apologyStatus()]);
    }

    /** @return array<string, array{string}> */
    public static function whatEndsTheWait(): array
    {
        return ['a person answers' => ['reply'], 'a person answers on Facebook' => ['facebook'], 'the AI gets it back' => ['ai'], 'the chat is closed' => ['closed']];
    }

    #[DataProvider('whatEndsTheWait')]
    public function test_there_is_no_apology_after(string $what): void
    {
        $this->nobodyAnswersFor(10);
        $this->end($what);
        $sent = count($this->meta->texts());
        $this->travel(20)->minutes();
        $this->timePasses();

        $this->assertCount($sent, $this->meta->texts());
        $this->assertNotContains(self::APOLOGY, $this->meta->texts());
    }

    /** The apology is saved, but Meta refused it for now. */
    #[DataProvider('whatEndsTheWait')]
    public function test_an_apology_that_waits_is_not_sent_any_more_after(string $what): void
    {
        $this->nobodyAnswersFor(10);
        $this->travel(11)->minutes();
        $this->meta->plan(FakeMeta::refuse(613));
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->assertSame(['sent', 'failed_retryable'], $this->states());

        $this->end($what);
        $this->assertSame('skipped', $this->states()[1]);
        $this->timePasses();
        $this->assertSame(1, array_count_values($this->meta->texts())[self::APOLOGY]);
        $this->assertNull(HandoffEpisode::query()->sole()->apology_sent_at);
    }

    /** The check of the sender itself, for an answer that did not touch the waiting apology. */
    public function test_the_apology_is_checked_directly_before_the_request(): void
    {
        $this->nobodyAnswersFor(10);
        $this->travel(11)->minutes();
        $this->meta->plan(FakeMeta::refuse(613));
        $this->artisan('messages:sweep')->assertSuccessful();
        HandoffEpisode::query()->sole()->update(['first_human_reply_at' => now()]);
        $this->timePasses();

        $this->assertSame([['sent', 'skipped'], 2], [$this->states(), count($this->meta->texts())]);
    }

    public function test_an_apology_that_could_not_be_sent_is_never_shown_as_sent(): void
    {
        $this->nobodyAnswersFor(1440);
        $this->travel(25)->hours();
        $this->timePasses();
        $this->assertSame([['sent', 'skipped'], 'apology_not_sent', null], [$this->states(), $this->apologyStatus(), $this->summary()[2]]);

        $this->messenger(self::says('bob', 'mid.9'))->assertOk();
        $this->setChat('human');
        HandoffEpisode::query()->latest('id')->first()->update(['timeout_at' => now(), 'next_check_at' => now()]);
        $this->meta->plan(['do' => 'close']);
        $this->artisan('messages:sweep')->assertSuccessful();
        $this->assertSame('apology_unclear', $this->apologyStatus());
        $this->timePasses();
        $this->assertSame(1, array_count_values($this->meta->texts())[self::APOLOGY]);
    }

    /** The first message is answered automatically, then a person takes the chat over and does not write. */
    private function nobodyAnswersFor(?int $limit): void
    {
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->putJson("/merchant/shops/{$this->a['shop']->id}/policy", ['handoff_timeout_minutes' => $limit])->assertOk();
        $this->messenger(self::says('ann', 'mid.1', 'Can somebody help me?'))->assertOk();
        $this->setChat('human');
    }

    private function end(string $what): void
    {
        match ($what) {
            'reply' => $this->replyAsPerson('Here I am.'),
            'facebook' => $this->messenger(self::answersOnFacebook('ann', 'm_fb_1'))->assertOk(),
            default => $this->setChat($what),
        };
    }

    private function apologyStatus(): string
    {
        return $this->chat((int) Conversation::query()->latest('id')->value('id'))['conversation']['timeout_apology_status'];
    }
}
