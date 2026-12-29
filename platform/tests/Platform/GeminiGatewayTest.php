<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Ai\Exceptions\AiFailedException;
use App\Infrastructure\Ai\GeminiAddress;
use App\Infrastructure\Ai\HttpGeminiAiGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

class GeminiGatewayTest extends AiGatewayContractTestCase
{
    private FakeGemini $gemini;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gemini = $this->fakeGemini();
    }

    protected function gateway(): AiGatewayContract
    {
        return new HttpGeminiAiGateway;
    }

    protected function credentials(): AiCredentials
    {
        return new AiCredentials('gemini', 'gemini-test-model', self::KEY);
    }

    protected function willReply(string $text): void
    {
        $this->gemini->plan(FakeGemini::reply($text));
    }

    protected function willCall(array ...$calls): void
    {
        $this->gemini->plan(FakeGemini::calls(...$calls));
    }

    protected function willFail(AiFailure $failure): void
    {
        $this->gemini->plan(match ($failure) {
            AiFailure::KeyRefused => FakeGemini::status(403),
            AiFailure::ModelUnknown => FakeGemini::status(404),
            AiFailure::LimitReached => FakeGemini::status(429),
            AiFailure::ProviderUnavailable => FakeGemini::status(500),
            default => ['do' => 'raw', 'body' => '{"candidates": [{"content"'],
        });
    }

    protected function accepted(): array
    {
        return array_map(static fn (array $request): bool => $request['refused'] === null, $this->gemini->requests());
    }

    public function test_the_request_has_the_form_google_documents(): void
    {
        $this->gateway()->answer($this->request());

        $sent = $this->gemini->requests()[0];
        $this->assertSame(['POST', '/models/gemini-test-model:generateContent', self::KEY], [$sent['method'], $sent['target'], $sent['key']]);
        $this->assertStringNotContainsString(self::KEY, $sent['raw']);
        $this->assertSame(['parts' => [['text' => 'You sell things.']]], $sent['body']['systemInstruction']);
        $this->assertSame([
            ['role' => 'user', 'parts' => [['text' => 'Hi']]],
            ['role' => 'model', 'parts' => [['text' => '[written by a person of the shop] Hello']]],
            ['role' => 'user', 'parts' => [['text' => 'Price?']]],
        ], $sent['body']['contents']);
        $this->assertSame(['search', 'reply'], array_column($sent['body']['tools'][0]['functionDeclarations'], 'name'));
        $this->assertSame(
            ['type' => 'object', 'properties' => ['words' => ['description' => 'Words.', 'type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['words']],
            $sent['body']['tools'][0]['functionDeclarations'][0]['parameters'],
        );
        $this->assertSame(['functionCallingConfig' => ['mode' => 'ANY']], $sent['body']['toolConfig']);
    }

    public function test_the_last_request_of_a_turn_allows_only_the_answer(): void
    {
        $this->gateway()->answer($this->request(mustAnswer: true));

        $this->assertSame(['mode' => 'ANY', 'allowedFunctionNames' => ['reply']], $this->gemini->requests()[0]['body']['toolConfig']['functionCallingConfig']);
    }

    /** @return array<string, array{array<string, mixed>, AiFailure}> */
    public static function answersOfGoogle(): array
    {
        $invalidKey = ['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]]];

        return [
            'a wrong key is a 400' => [FakeGemini::status(400, $invalidKey), AiFailure::KeyRefused],
            'no free use in this country' => [FakeGemini::status(400, ['error' => ['status' => 'FAILED_PRECONDITION']]), AiFailure::KeyRefused],
            'another 400' => [FakeGemini::status(400), AiFailure::AnswerUnusable],
            'not allowed' => [FakeGemini::status(401), AiFailure::KeyRefused],
            'credit used up' => [FakeGemini::status(402), AiFailure::LimitReached],
            'overloaded' => [FakeGemini::status(503), AiFailure::ProviderUnavailable],
            'gone without a word' => [['do' => 'close'], AiFailure::ProviderUnavailable],
            'plain text instead of the form' => [['do' => 'text', 'text' => 'It costs 5.'], AiFailure::AnswerUnusable],
            'nothing at all' => [['do' => 'raw', 'body' => '{"promptFeedback": {"blockReason": "SAFETY"}}'], AiFailure::AnswerUnusable],
        ];
    }

    /** @param  array<string, mixed>  $step */
    #[DataProvider('answersOfGoogle')]
    public function test_each_answer_of_google_has_its_reason(array $step, AiFailure $failure): void
    {
        $this->gemini->plan($step);

        $this->assertSame($failure, $this->failureOf());
    }

    public function test_a_redirect_is_not_followed_with_the_key(): void
    {
        $this->gemini->plan(['do' => 'redirect', 'to' => "{$this->gemini->url}/elsewhere"], FakeGemini::reply('Followed.'));

        $this->assertSame(AiFailure::ProviderUnavailable, $this->failureOf());
        $this->assertCount(1, $this->gemini->requests());
    }

    public function test_a_provider_that_hangs_is_given_up_when_the_time_is_over(): void
    {
        $this->gemini->plan(['do' => 'hang']);
        $started = microtime(true);

        try {
            $this->gateway()->answer($this->request(seconds: 1.5));
            $this->fail('No failure was reported.');
        } catch (AiFailedException $e) {
            $this->assertSame(AiFailure::ProviderUnavailable, $e->reason);
        }
        $this->assertEqualsWithDelta(1.5, microtime(true) - $started, 1.0);
    }

    public function test_no_other_address_than_googles_is_possible_on_a_real_server(): void
    {
        $this->assertSame($this->gemini->url, GeminiAddress::base());

        $this->app['env'] = 'production';
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta', GeminiAddress::base());
        $this->assertStringContainsString('is ignored', GeminiAddress::problems()[0]);

        $this->app['env'] = 'testing';
        foreach (['http://elsewhere.example:80', 'http://127.0.0.1:1@elsewhere.example', 'https://127.0.0.1:1', "http://127.0.0.1:1\n"] as $address) {
            config()->set('assistant.gemini_test_url', $address);
            $this->assertNotSame($address, GeminiAddress::base());
        }
    }

    private function failureOf(): ?AiFailure
    {
        try {
            $this->gateway()->answer($this->request());

            return null;
        } catch (AiFailedException $e) {
            return $e->reason;
        }
    }
}
