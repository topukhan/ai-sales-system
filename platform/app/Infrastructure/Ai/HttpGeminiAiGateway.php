<?php

declare(strict_types=1);

namespace App\Infrastructure\Ai;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\DTOs\ToolCall;
use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Ai\Exceptions\AiFailedException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use stdClass;
use Throwable;

/**
 * Gemini's generateContent with native function calling. The key goes in a header and nowhere else, redirects are not
 * followed, and nothing of a request or an answer is put into an exception.
 */
final class HttpGeminiAiGateway implements AiGatewayContract
{
    private const CONNECT_SECONDS = 3;

    public function answer(AiRequest $request): AiAnswer
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('A request to an AI must not hold database locks.');
        }
        $url = GeminiAddress::base().'/models/'.rawurlencode($request->credentials->model).':generateContent';

        try {
            $response = Http::acceptJson()->withoutRedirecting()
                ->withHeaders(['x-goog-api-key' => $request->credentials->apiKey])
                ->connectTimeout(min(self::CONNECT_SECONDS, $request->secondsLeft))->timeout($request->secondsLeft)
                ->post($url, GeminiPayload::of($request));
        } catch (Throwable) {
            throw new AiFailedException(AiFailure::ProviderUnavailable);
        }

        if ($response->status() !== 200) {
            throw new AiFailedException($this->failure($response->status(), $response->body()));
        }

        return $this->read($response->body(), $request->answer->name);
    }

    private function failure(int $status, string $body): AiFailure
    {
        return match (true) {
            // Google answers a wrong or expired key with 400, not 401.
            $status === 400 && str_contains($body, '"API_KEY_INVALID"'),
            // No free use in this country: the key cannot be used as it is.
            $status === 400 && str_contains($body, '"FAILED_PRECONDITION"'),
            $status === 401, $status === 403 => AiFailure::KeyRefused,
            $status === 404 => AiFailure::ModelUnknown,
            $status === 402, $status === 429 => AiFailure::LimitReached,
            $status === 400 => AiFailure::AnswerUnusable,
            default => AiFailure::ProviderUnavailable,
        };
    }

    /** Read as objects, so that an empty object goes back as one. */
    private function read(string $body, string $answerForm): AiAnswer
    {
        $decoded = json_decode($body);
        $candidates = $decoded instanceof stdClass ? ($decoded->candidates ?? null) : null;
        $parts = is_array($candidates) ? ($candidates[0]->content->parts ?? null) : null;
        $calls = [];
        foreach (is_array($parts) ? $parts : [] as $part) {
            $name = $part->functionCall->name ?? null;
            if (is_string($name)) {
                $arguments = json_decode((string) json_encode($part->functionCall->args ?? new stdClass), true);
                $calls[] = new ToolCall($name, is_array($arguments) ? $arguments : [], (string) json_encode($part, JSON_PRESERVE_ZERO_FRACTION));
            }
        }
        if ($calls === []) {
            // Plain text, a blocked prompt, a broken function call: none of them is an answer in our form.
            throw new AiFailedException(AiFailure::AnswerUnusable);
        }
        $isFinal = array_diff(array_column($calls, 'name'), [$answerForm]) === [];

        return $isFinal ? AiAnswer::reply($calls[0]->arguments, $calls) : AiAnswer::calls($calls);
    }
}
