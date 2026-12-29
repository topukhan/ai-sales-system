<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\MerchantQuestion;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\FakeGemini;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/** Two real processes at the same moment: answers, takeovers, closing, a turn of the AI and an outage. */
class AiSameMomentTest extends AiQuestionTestCase
{
    use HoldsLocks;

    public function test_two_people_answer_at_once_and_one_answer_is_sent(): void
    {
        $this->asksTheShop();
        $second = $this->member($this->a['tenant']->id, 'second', 'staff')->user;

        $answers = $this->together([
            fn (): RequestProcess => $this->answering($this->a['user'], 'Yes.'),
            fn (): RequestProcess => $this->answering($second, 'No.'),
        ]);

        $this->assertSame([200, 422], array_column($answers, 'status'));
        $this->assertStringContainsString('has already answered this question', $answers[1]['body']);
        $this->assertSame(['It is in stock.'."\n\n".self::PASSED_ON, 'Yes.'], $this->meta->texts());
    }

    public function test_the_same_request_twice_at_once_sends_once(): void
    {
        $this->asksTheShop();

        $answers = $this->together([
            fn (): RequestProcess => $this->answering($this->a['user'], 'Yes.'),
            fn (): RequestProcess => $this->answering($this->a['user'], 'Yes.'),
        ]);

        $this->assertSame([200, 200], array_column($answers, 'status'));
        $this->assertCount(2, $this->meta->texts());
    }

    /** @return array<string, array{string, bool, ?string}> The other change, whether the answer is first, why it is not sent. */
    public static function changes(): array
    {
        return [
            'answer, then takeover' => ['human', true, null],
            'takeover, then answer' => ['human', false, 'human_takeover'],
            'answer, then closing' => ['closed', true, null],
            'closing, then answer' => ['closed', false, 'chat_closed'],
        ];
    }

    #[DataProvider('changes')]
    public function test_an_answer_at_the_moment_of_a_takeover_or_closing(string $status, bool $isAnswerFirst, ?string $notSent): void
    {
        $this->asksTheShop();
        $path = "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatId()}/status";
        $starts = [
            fn (): RequestProcess => $this->answering($this->a['user'], 'Yes.'),
            fn (): RequestProcess => $this->asking($this->a['user'], ['PATCH', $path, ['status' => $status]]),
        ];

        $answers = $this->together($isAnswerFirst ? $starts : array_reverse($starts));

        $this->assertSame([200, 200], array_column($answers, 'status'));
        $this->assertSame($notSent, MerchantQuestion::query()->sole()->not_sent_reason);
        $this->assertCount($notSent === null ? 2 : 1, $this->meta->texts());
        $this->assertSame($status, $this->chat()['conversation']['inbox_status'] === 'closed' ? 'closed' : $this->summary()[0]);
    }

    /** @return array<string, array{bool}> */
    public static function orders(): array
    {
        return ['the answer first' => [true], 'the turn first' => [false]];
    }

    #[DataProvider('orders')]
    public function test_an_answer_and_a_turn_of_the_ai_both_reach_the_customer_once(bool $isAnswerFirst): void
    {
        $this->asksTheShop();
        config()->set('queue.default', 'database');
        $this->gemini->plan(FakeGemini::reply('We have it in blue.', 'product'));
        $this->customerSays('Any blue one?', 2);
        $this->saveTheMessage();
        $starts = [
            fn (): RequestProcess => $this->answering($this->a['user'], 'Yes.'),
            fn (): AppProcess => $this->worker(),
        ];

        $this->together($isAnswerFirst ? $starts : array_reverse($starts));
        // The worker saved the reply and queued its sending.
        $this->work();

        $this->assertEqualsCanonicalizing(['It is in stock.'."\n\n".self::PASSED_ON, 'Yes.', 'We have it in blue.'], $this->meta->texts());
        $this->assertSame(['ai', 'open', null], $this->summary());
    }

    /** @return array<string, array{int, int}> The status of Gemini, and attempts that failed before. */
    public static function outages(): array
    {
        return ['a refused key' => [403, 0], 'the second failure of a provider that is down' => [500, 1]];
    }

    /** The scheduler of two servers finds the same due chat. */
    #[DataProvider('outages')]
    public function test_two_workers_in_an_outage_tell_the_customer_once(int $status, int $before): void
    {
        config()->set('queue.default', 'database');
        $this->gemini->plan(FakeGemini::status($status) + ['repeat' => true]);
        $this->customerSays('How much is it?');
        $this->saveTheMessage();
        if ($before > 0) {
            $this->saveTheMessage();
        }
        DB::table('conversations')->update(['turn_next_check_at' => now()->subMinute()]);
        $sweep = fn (): AppProcess => AppProcess::artisan(['messages:sweep'], ['QUEUE_CONNECTION' => 'sync'] + $this->workerEnvironment());

        $this->together([$sweep, $sweep]);

        $this->assertSame(['Sorry, I cannot answer right now. Your message is saved and will be answered later.'], $this->meta->texts());
        $this->assertCount($before + 1, $this->gemini->requests());
    }

    /** One job of the queue, in this process. */
    private function saveTheMessage(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
    }

    /**
     * @param  list<Closure(): (AppProcess|RequestProcess)>  $starts
     * @return list<array{status: int, body: string}>
     */
    private function together(array $starts): array
    {
        return $this->whileHolding('conversations', ['id' => $this->chatId()], $starts);
    }

    private function answering(User $user, string $answer): RequestProcess
    {
        return $this->asking($user, ['POST', $this->answerPath(), ['answer' => $answer]]);
    }

    /** @param  array{string, string, array<string, mixed>}  $request */
    private function asking(User $user, array $request): RequestProcess
    {
        $switch = ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]];

        // As on a server: every process has the same settings.
        return new RequestProcess($user, [$switch, $request], environment: ['AUTO_REPLY' => 'ai']);
    }

    private function worker(): AppProcess
    {
        return AppProcess::artisan(['queue:work', 'database', '--once', '--sleep=0'], $this->workerEnvironment());
    }

    /** @return array<string, string> */
    private function workerEnvironment(): array
    {
        return ['AUTO_REPLY' => 'ai', 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database', 'GEMINI_TEST_URL' => $this->gemini->url];
    }
}
