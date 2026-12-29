<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiMessage;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolDefinition;
use App\Domain\Ai\DTOs\ToolExchange;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Ai\Exceptions\AiFailedException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** What every gateway has to do. A new provider gets a subclass that plays the part of its server. */
abstract class AiGatewayContractTestCase extends PlatformTestCase
{
    protected const KEY = 'fake-contract-key-0001';

    abstract protected function gateway(): AiGatewayContract;

    abstract protected function credentials(): AiCredentials;

    abstract protected function willReply(string $text): void;

    /** @param  array{0: string, 1: array<string, mixed>}  ...$calls */
    abstract protected function willCall(array ...$calls): void;

    abstract protected function willFail(AiFailure $failure): void;

    /** @return list<bool> For each request the provider got: was it one it accepts? */
    abstract protected function accepted(): array;

    public function test_the_final_answer_arrives_in_the_form_that_was_asked_for(): void
    {
        $this->willReply('হ্যাঁ, আছে।');

        $answer = $this->gateway()->answer($this->request());

        $this->assertSame([['topic' => 'other', 'text' => 'হ্যাঁ, আছে।'], []], [$answer->reply, $answer->calls]);
    }

    public function test_parallel_calls_go_back_with_their_results_and_the_provider_accepts_them(): void
    {
        $this->willCall(['search', ['words' => ['shirt', 'শার্ট']]], ['search', ['words' => ['cap']]]);
        $first = $this->gateway()->answer($this->request());

        $this->assertNull($first->reply);
        $this->assertSame(['search', 'search'], array_column($first->calls, 'name'));
        $this->assertSame([['words' => ['shirt', 'শার্ট']], ['words' => ['cap']]], array_column($first->calls, 'arguments'));

        // A second round on top of the first: every earlier call keeps what belongs to it.
        $rounds = [array_map(static fn ($call): ToolExchange => new ToolExchange($call, ToolResult::ok('found')), $first->calls)];
        $this->willCall(['search', []]);
        $second = $this->gateway()->answer($this->request($rounds));
        $rounds[] = [new ToolExchange($second->calls[0], ToolResult::refused('invalid_arguments'))];
        $this->willReply('Done.');

        $this->assertSame(['topic' => 'other', 'text' => 'Done.'], $this->gateway()->answer($this->request($rounds))->reply);
        $this->assertSame([true, true, true], $this->accepted());
    }

    /** @return array<string, array{AiFailure}> */
    public static function failures(): array
    {
        $cases = [AiFailure::KeyRefused, AiFailure::ModelUnknown, AiFailure::LimitReached, AiFailure::ProviderUnavailable, AiFailure::AnswerUnusable];

        return array_combine(array_column($cases, 'value'), array_map(static fn (AiFailure $f): array => [$f], $cases));
    }

    #[DataProvider('failures')]
    public function test_a_failure_is_a_fixed_reason_without_the_key_or_anything_of_the_provider(AiFailure $failure): void
    {
        $this->willFail($failure);

        try {
            $this->gateway()->answer($this->request());
            $this->fail('No failure was reported.');
        } catch (AiFailedException $e) {
            $this->assertSame($failure, $e->reason);
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::KEY, (string) $e);
            $this->assertStringNotContainsString('Secret words', (string) $e);
        }
    }

    public function test_no_request_is_made_while_a_transaction_holds_locks(): void
    {
        $this->expectException(LogicException::class);

        DB::transaction(fn () => $this->gateway()->answer($this->request()));
    }

    public function test_the_key_does_not_show_when_a_request_is_printed_or_encoded(): void
    {
        $request = $this->request();

        $this->assertStringNotContainsString(self::KEY, (string) json_encode($request));
        $this->assertStringNotContainsString(self::KEY, print_r($request->credentials, true));
    }

    /** @param  list<list<ToolExchange>>  $rounds */
    protected function request(array $rounds = [], float $seconds = 10, bool $mustAnswer = false): AiRequest
    {
        $text = new InputRules(['text' => ['type' => 'text', 'description' => 'The message.']]);
        $words = new InputRules(['words' => ['type' => 'texts', 'description' => 'Words.']]);

        return new AiRequest(
            'You sell things.',
            [new AiMessage(AiMessage::CUSTOMER, 'Hi'), new AiMessage(AiMessage::PERSON, 'Hello'), new AiMessage(AiMessage::CUSTOMER, 'Price?')],
            [new ToolDefinition('search', 'Finds things.', $words)],
            new ToolDefinition('reply', 'Answers.', $text),
            $rounds,
            $this->credentials(),
            $seconds,
            $mustAnswer,
        );
    }
}
