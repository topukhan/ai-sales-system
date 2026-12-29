<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;
use Tests\Support\FakeMeta;

/** The AI cannot be asked. One honest notice, the chat stays with the AI, and a later turn ends it. */
class AiOutageTest extends AiTestCase
{
    private const SORRY = 'Sorry, I cannot answer right now. Your message is saved and will be answered later.';

    /** @return array<string, array{string, string}> */
    public static function languages(): array
    {
        return [
            'bn' => ['দাম কত?', 'দুঃখিত, এই মুহূর্তে উত্তর দিতে পারছি না। আপনার মেসেজ রাখা হয়েছে, পরে উত্তর দেওয়া হবে।'],
            'banglish' => ['dam koto?', 'Dukkhito, ei muhurte uttor dite parchi na. Apnar message rakha hoyeche, pore uttor deya hobe.'],
            'en' => ['How much is it?', self::SORRY],
        ];
    }

    /** Waiting cannot repair a refused key: the customer hears at once, and the model is not asked again. */
    #[DataProvider('languages')]
    public function test_a_refused_key_brings_the_notice_at_once_and_no_more_attempts(string $question, string $sorry): void
    {
        $this->gemini->plan(FakeGemini::status(403) + ['repeat' => true]);

        $this->customerSays($question);
        $this->timePasses();

        $this->assertSame([$sorry], $this->meta->texts());
        $this->assertCount(1, $this->gemini->requests());
        $this->assertSame(['ai', 'waiting_merchant', 'ai_key_refused'], $this->summary());
        $this->assertSame('ai_key_refused', $this->chat()['conversation']['ai_outage_reason']);
        $this->assertSame([true, null], [$this->chat()['conversation']['can_retry'], $this->chat()['conversation']['handoff_reason']]);
        $this->assertSame(0, HandoffEpisode::query()->count());
    }

    #[DataProvider('languages')]
    public function test_a_provider_that_is_down_brings_the_notice_after_the_second_failure_and_only_once(string $question, string $sorry): void
    {
        $this->gemini->plan(FakeGemini::status(500) + ['repeat' => true]);

        $this->customerSays($question);
        $this->assertSame([], $this->meta->texts());
        $this->assertSame('ai_provider_unavailable', $this->chat()['conversation']['ai_outage_reason']);
        $this->timePasses(10);
        $this->customerSays($question, 2);
        $this->timePasses(10);

        $this->assertSame([$sorry], $this->meta->texts());
        $this->assertSame(['ai', 'waiting_merchant', 'ai_provider_unavailable'], $this->summary());
    }

    public function test_the_next_turn_that_succeeds_answers_everything_open_once_and_ends_the_outage(): void
    {
        $this->gemini->plan(FakeGemini::status(403));
        $this->customerSays('How much is it?');
        $this->gemini->plan(FakeGemini::reply('Here I am.'));

        $this->customerSays('Hello?', 2);
        $this->timePasses();

        $this->assertSame([self::SORRY, 'Here I am.'], $this->meta->texts());
        $asked = array_column($this->gemini->requests()[1]['body']['contents'], 'parts');
        $this->assertStringContainsString('How much is it?', (string) json_encode($asked));
        $this->assertSame([null, false, 0], [$this->chat()['conversation']['ai_outage_reason'], $this->chat()['conversation']['can_retry'], $this->chat()['conversation']['open_questions']]);
        $this->assertSame(['ai', 'open', null], $this->summary());

        // Another outage later has a notice of its own.
        $this->gemini->plan(FakeGemini::status(403));
        $this->customerSays('And?', 3);
        $this->assertSame([self::SORRY, 'Here I am.', self::SORRY], $this->meta->texts());
    }

    public function test_a_notice_that_still_waits_when_the_ai_is_back_is_not_sent(): void
    {
        config()->set('queue.default', 'database');
        $this->gemini->plan(FakeGemini::status(403));
        $this->meta->plan(FakeMeta::refuse(613));
        $this->customerSays('How much is it?');
        $this->work();
        $this->gemini->plan(FakeGemini::reply('Here I am.'));

        $this->customerSays('Hello?', 2);
        $this->work();
        $this->timePasses();
        $this->work();

        $this->assertSame(['skipped', 'sent'], $this->states());
    }

    public function test_try_again_answers_once_even_when_pressed_twice(): void
    {
        config()->set('queue.default', 'database');
        $this->gemini->plan(FakeGemini::status(403));
        $this->customerSays('How much is it?');
        $this->work();
        $this->gemini->plan(FakeGemini::reply('Here I am.'));

        $this->assertTrue($this->retry()->assertOk()->json('retrying'));
        $this->retry()->assertOk();
        $this->work();
        $this->assertFalse($this->retry()->assertOk()->json('retrying'));
        $this->work();

        $this->assertSame([self::SORRY, 'Here I am.'], $this->meta->texts());
        $this->assertCount(2, $this->gemini->requests());
    }

    public function test_the_setup_page_shows_the_last_failure_until_an_answer_or_another_key(): void
    {
        $this->assertNull($this->shownFailure());
        $this->gemini->plan(FakeGemini::status(403));
        $this->customerSays('How much is it?');
        $since = $this->shownFailure();
        $this->assertSame('The AI provider refused the key.', $since['message']);

        // A later failure keeps the time the AI stopped working.
        $this->travel(1)->hours();
        $this->gemini->plan(FakeGemini::status(429));
        $this->customerSays('Hello?', 2);
        $this->assertSame(['The limit of your AI key is reached.', $since['since']], [$this->shownFailure()['message'], $this->shownFailure()['since']]);
        $this->assertStringNotContainsString('Secret words', (string) json_encode($this->shownFailure()));

        $this->gemini->plan(FakeGemini::reply('Here I am.'));
        $this->customerSays('Still there?', 3);
        $this->assertNull($this->shownFailure());

        $this->gemini->plan(FakeGemini::status(403));
        $this->customerSays('Again?', 4);
        $this->assertNotNull($this->shownFailure());
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->putJson("/merchant/shops/{$this->a['shop']->id}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000002'])->assertOk();
        $this->assertNull($this->shownFailure());
    }

    /** The notice is one of the server's automatic messages: with the switch off it does not leave. */
    public function test_with_automatic_replies_switched_off_the_waiting_notice_is_not_sent(): void
    {
        $this->gemini->plan(FakeGemini::status(403));
        $this->meta->plan(FakeMeta::refuse(613));
        $this->customerSays('How much is it?');
        config()->set('messaging.auto_reply', 'off');

        $this->timePasses();

        $this->assertSame(['skipped'], $this->states());
    }

    public function test_a_person_who_takes_the_chat_over_ends_the_outage(): void
    {
        $this->gemini->plan(FakeGemini::status(403));
        $this->customerSays('How much is it?');

        $this->setChat('human');

        $this->assertSame([null, false], [$this->chat()['conversation']['ai_outage_reason'], $this->chat()['conversation']['can_retry']]);
    }

    private function retry(): TestResponse
    {
        // A worker in this process started a new scope. A route keeps its controller, which would hold the old one.
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        $chat = Conversation::query()->value('id');

        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chat}/retry");
    }

    /** @return ?array{message: string, since: string} */
    private function shownFailure(): ?array
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->getJson("/merchant/shops/{$this->a['shop']->id}/setup")->assertOk()->json('ai_failure');
    }
}
