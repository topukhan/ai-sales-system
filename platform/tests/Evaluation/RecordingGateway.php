<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\Exceptions\AiFailedException;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;

/**
 * Stands in front of the real gateway and notes what was asked for. It changes nothing. From the HTTP traffic only
 * fields of the two bodies are taken: no header, so never the key.
 */
final class RecordingGateway implements AiGatewayContract
{
    /** @var list<array<string, mixed>> */
    public array $log = [];

    /** @var array<string, mixed> What the running request sent and got. */
    private array $wire = [];

    public function __construct(private readonly AiGatewayContract $real)
    {
        Event::listen(RequestSending::class, function (RequestSending $event): void {
            if (! str_contains($event->request->url(), ':generateContent')) {
                return;
            }
            $body = $event->request->data();
            $contents = $body['contents'] ?? [];
            $this->wire = [
                'temperature' => $body['generationConfig']['temperature'] ?? 'provider default',
                'system' => $body['systemInstruction']['parts'][0]['text'] ?? '',
                // The results that are new in this request.
                'tool_results' => array_column(end($contents)['parts'] ?? [], 'functionResponse'),
            ];
        });
        Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
            if (str_contains($event->request->url(), ':generateContent')) {
                $this->wire['model_version'] = $event->response->json('modelVersion');
            }
        });
    }

    public function answer(AiRequest $request): AiAnswer
    {
        $this->wire = [];
        $started = hrtime(true);
        $note = function (array $calls, ?array $reply, ?string $failure) use ($started): void {
            $this->log[] = ['calls' => $calls, 'reply' => $reply, 'failure' => $failure, 'ms' => intdiv(hrtime(true) - $started, 1_000_000)]
                + $this->wire + ['model_version' => null];
        };
        try {
            $answer = $this->real->answer($request);
        } catch (AiFailedException $e) {
            $note([], null, $e->reason->value);

            throw $e;
        }
        $calls = [];
        foreach ([...$answer->calls, ...$answer->replyCalls] as $call) {
            $calls[] = ['name' => $call->name, 'arguments' => $call->arguments];
        }
        $note($calls, $answer->reply === null ? null : [
            'topic' => is_string($answer->reply['topic'] ?? null) ? $answer->reply['topic'] : '',
            'text' => is_string($answer->reply['text'] ?? null) ? trim($answer->reply['text']) : '',
        ], null);

        return $answer;
    }
}
