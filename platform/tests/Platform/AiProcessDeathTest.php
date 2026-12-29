<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Conversations\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\FakeGemini;
use Tests\Support\RequestProcess;

/** A process that dies between two steps leaves nothing half done and, after recovery, nothing twice. */
class AiProcessDeathTest extends AiQuestionTestCase
{
    /** @return array<string, array{string, int}> Where the worker dies, and how much of the turn is saved then. */
    public static function turnPoints(): array
    {
        return ['before the commit' => ['question written', 0], 'right after the commit' => ['question saved', 1]];
    }

    #[DataProvider('turnPoints')]
    public function test_a_question_and_its_sentence_are_saved_together_or_not_at_all(string $point, int $saved): void
    {
        config()->set('queue.default', 'database');
        $plan = [FakeGemini::calls(['askMerchant', ['question' => self::QUESTION]]), FakeGemini::reply('It is in stock.', 'product')];
        $this->gemini->plan(...$plan, ...$plan);
        $this->customerSays(self::QUESTION);
        $this->saveTheMessage();

        $this->assertTrue($this->dyingWorker($point)->wasKilled());

        $this->assertSame([$saved, $saved], [MerchantQuestion::query()->count(), Message::query()->where('role', 'assistant')->count()]);
        $this->timePasses();
        $this->work();

        $this->assertSame(1, MerchantQuestion::query()->count());
        $this->assertSame(['It is in stock.'."\n\n".self::PASSED_ON], $this->meta->texts());
    }

    /** @return array<string, array{string}> */
    public static function outagePoints(): array
    {
        return ['before the commit' => ['outage written'], 'right after the commit' => ['outage saved']];
    }

    #[DataProvider('outagePoints')]
    public function test_the_notice_of_an_outage_is_sent_once(string $point): void
    {
        config()->set('queue.default', 'database');
        $this->gemini->plan(FakeGemini::status(403) + ['repeat' => true]);
        $this->customerSays('How much is it?');
        $this->saveTheMessage();

        $this->assertTrue($this->dyingWorker($point)->wasKilled());

        $this->timePasses();
        $this->work();
        $this->timePasses();
        $this->work();

        $this->assertSame(['Sorry, I cannot answer right now. Your message is saved and will be answered later.'], $this->meta->texts());
        $this->assertSame(['ai', 'waiting_merchant', 'ai_key_refused'], $this->summary());
    }

    /** @return array<string, array{string, string}> */
    public static function answerPoints(): array
    {
        return ['before the commit' => ['answer written', 'open'], 'right after the commit' => ['answer saved', 'answered']];
    }

    #[DataProvider('answerPoints')]
    public function test_an_answer_is_saved_with_its_message_or_not_at_all(string $point, string $state): void
    {
        $this->asksTheShop();
        $request = [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            ['POST', $this->answerPath(), ['answer' => 'Yes.']],
        ];

        // With a queue of its own the process dies before anything is sent, not in the middle of sending.
        config()->set('queue.default', 'database');
        $this->assertTrue((new RequestProcess($this->a['user'], $request, $point, ['QUEUE_CONNECTION' => 'database']))->wasKilled());

        $this->assertSame($state, MerchantQuestion::query()->sole()->state);
        $this->assertSame($state === 'open' ? 0 : 1, Message::query()->whereNotNull('answers_question_id')->count());
        $this->timePasses();
        // The person presses again.
        $this->answers('Yes.')->assertOk();
        $this->work();
        $this->timePasses();
        $this->work();

        $this->assertSame(['It is in stock.'."\n\n".self::PASSED_ON, 'Yes.'], $this->meta->texts());
    }

    /** The job of the webhook runs here, so the next job of the queue is the turn of the AI. */
    private function saveTheMessage(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
    }

    private function dyingWorker(string $point): AppProcess
    {
        return AppProcess::artisan(['queue:work', 'database', '--once', '--sleep=0'], [
            'AUTO_REPLY' => 'ai', 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database', 'GEMINI_TEST_URL' => $this->gemini->url,
        ], $point);
    }
}
