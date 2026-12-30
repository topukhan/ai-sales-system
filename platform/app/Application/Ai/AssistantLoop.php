<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Messaging\MessagingSettings;
use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiMessage;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\DTOs\LoopAnswer;
use App\Domain\Ai\DTOs\ToolCall;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolExchange;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Ai\Enums\RefusalReason;
use App\Domain\Ai\Enums\ReplyTopic;
use App\Domain\Ai\Exceptions\AiFailedException;

/**
 * Ask, run the tools, ask again, until the model answers with something that may be sent. At most ROUNDS rounds of
 * tools, one more try after a refused answer, and one time limit for all of it. No database transaction is open here.
 */
final class AssistantLoop
{
    private const ROUNDS = 4;

    private const CALLS_PER_ROUND = 8;

    public function __construct(
        private readonly AiProviders $providers,
        private readonly ToolRunner $tools,
        private readonly MessagingSettings $settings,
    ) {}

    /**
     * @param  list<AiMessage>  $messages
     *
     * @throws AiFailedException
     */
    public function run(AgentProfile $profile, string $system, array $messages, AiCredentials $credentials, ToolContext $context, ReplyReview $review): LoopAnswer
    {
        $deadline = hrtime(true) + $this->settings->aiTurnSeconds() * 1_000_000_000;
        $gateway = $this->providers->gateway($credentials->provider);
        $rounds = $questions = [];
        $toolRounds = 0;
        $wasRefused = false;
        while (true) {
            $left = ($deadline - hrtime(true)) / 1_000_000_000;
            if ($left <= 0.1) {
                // No time for another try: what was refused stays refused.
                return $wasRefused ? LoopAnswer::refused($questions) : throw new AiFailedException(AiFailure::ProviderUnavailable);
            }
            $answer = $gateway->answer(new AiRequest($system, $messages, $profile->definitions(), $profile->prompt->answer(), $rounds, $credentials, $left, $toolRounds === self::ROUNDS));

            if ($answer->reply !== null) {
                [$topic, $text] = $this->read($profile, $answer);
                $reason = $topic->isWrittenByAi() ? $review->refusal($text, $rounds) : null;
                if ($reason === null) {
                    return LoopAnswer::reply($topic, $text, $questions);
                }
                $review->record($reason, $topic);
                if ($wasRefused) {
                    return LoopAnswer::refused($questions);
                }
                $wasRefused = true;
                $rounds[] = $this->refusalOf($profile, $answer, $reason);

                continue;
            }
            if ($toolRounds === self::ROUNDS) {
                $review->record(RefusalReason::ToolRounds, null);

                return LoopAnswer::refused($questions);
            }
            $toolRounds++;
            $rounds[] = $exchanges = $this->runCalls($profile, $context, $answer->calls);
            $questions = [...$questions, ...$this->questionsIn($exchanges)];
            $handoff = $this->handoff($exchanges);
            if ($handoff !== null) {
                return $handoff;
            }
        }
    }

    /** @return array{ReplyTopic, string} */
    private function read(AgentProfile $profile, AiAnswer $answer): array
    {
        if (! $profile->prompt->answer()->rules->accepts($answer->reply)) {
            throw new AiFailedException(AiFailure::AnswerUnusable);
        }

        return [ReplyTopic::from($answer->reply['topic']), trim($answer->reply['text'])];
    }

    /** @return list<ToolExchange> The answer of the model, with why it was not sent. */
    private function refusalOf(AgentProfile $profile, AiAnswer $answer, RefusalReason $reason): array
    {
        $calls = $answer->replyCalls ?: [new ToolCall($profile->prompt->answer()->name, $answer->reply)];

        return array_map(static fn (ToolCall $call): ToolExchange => new ToolExchange($call, ToolResult::refused($reason->value)), $calls);
    }

    /**
     * @param  list<ToolCall>  $calls
     * @return list<ToolExchange>
     */
    private function runCalls(AgentProfile $profile, ToolContext $context, array $calls): array
    {
        $answerForm = $profile->prompt->answer()->name;
        $exchanges = [];
        foreach ($calls as $number => $call) {
            // An answer written before the results of its own round are known is not used.
            $result = $call->name === $answerForm
                ? ToolResult::refused('answer_after_results')
                : $this->tools->run($context, $profile, $call, $number >= self::CALLS_PER_ROUND);
            $exchanges[] = new ToolExchange($call, $result);
        }

        return $exchanges;
    }

    /**
     * @param  list<ToolExchange>  $exchanges
     * @return list<string>
     */
    private function questionsIn(array $exchanges): array
    {
        return array_values(array_map(
            static fn (ToolExchange $exchange): string => $exchange->call->arguments['question'],
            array_filter($exchanges, static fn (ToolExchange $exchange): bool => $exchange->result->code === 'question_noted'),
        ));
    }

    /**
     * A handover wins over a catalog that is down in the same round: a person gets the chat either way.
     *
     * @param  list<ToolExchange>  $exchanges
     */
    private function handoff(array $exchanges): ?LoopAnswer
    {
        foreach ($exchanges as $exchange) {
            if ($exchange->result->code === 'handoff_requested') {
                return LoopAnswer::handoff($exchange->result->data['reason']);
            }
        }
        foreach ($exchanges as $exchange) {
            if ($exchange->result->code === 'source_unavailable') {
                throw new AiFailedException(AiFailure::CatalogUnavailable);
            }
        }

        return null;
    }
}
