<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\Exceptions\AiFailedException;

/** Stands in front of the real gateway and notes what was asked for. It changes nothing. The key is never noted. */
final class RecordingGateway implements AiGatewayContract
{
    /** @var list<array{calls: list<array{name: string, arguments: array<array-key, mixed>}>, reply: ?array{topic: string, text: string}, failure: ?string, ms: int}> */
    public array $log = [];

    public function __construct(private readonly AiGatewayContract $real) {}

    public function answer(AiRequest $request): AiAnswer
    {
        $started = hrtime(true);
        $took = static fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        try {
            $answer = $this->real->answer($request);
        } catch (AiFailedException $e) {
            $this->log[] = ['calls' => [], 'reply' => null, 'failure' => $e->reason->value, 'ms' => $took()];

            throw $e;
        }
        $calls = [];
        foreach ([...$answer->calls, ...$answer->replyCalls] as $call) {
            $calls[] = ['name' => $call->name, 'arguments' => $call->arguments];
        }
        $reply = $answer->reply === null ? null : [
            'topic' => is_string($answer->reply['topic'] ?? null) ? $answer->reply['topic'] : '',
            'text' => is_string($answer->reply['text'] ?? null) ? trim($answer->reply['text']) : '',
        ];
        $this->log[] = ['calls' => $calls, 'reply' => $reply, 'failure' => null, 'ms' => $took()];

        return $answer;
    }
}
