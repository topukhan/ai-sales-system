<?php

declare(strict_types=1);

namespace App\Infrastructure\Ai;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiGenerationRequest;
use App\Domain\Ai\DTOs\AiGenerationResponse;
use App\Domain\Ai\Exceptions\AiGatewayUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Stateless thin HTTP Gemini adapter chosen per M2.7 laravel/ai spike verdict:
 * resolves per-merchant BYOK key strictly per call in x-goog-api-key header,
 * zero singleton worker retention across tenants, zero key in URL or logs.
 */
final class HttpGeminiAiGateway implements AiGatewayContract
{
    public function __construct(
        private readonly string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta',
        private readonly int $timeoutSeconds = 8,
    ) {}

    public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse
    {
        $apiKey = trim((string) ($credentials?->apiKey ?? config('ai.gemini.key', '')));
        $model = trim((string) ($credentials?->model ?? config('ai.gemini.model', 'gemini-2.5-flash')));

        if ($apiKey === '' || $model === '') {
            throw new AiGatewayUnavailableException('AI provider credentials are not configured.', 'ai_missing_credentials');
        }

        $url = rtrim($this->baseUrl, '/').'/models/'.rawurlencode($model).':generateContent';

        try {
            /** @var Response $response */
            $response = Http::timeout($this->timeoutSeconds)
                ->acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->post($url, $this->buildPayload($request));
        } catch (ConnectionException) {
            throw new AiGatewayUnavailableException('AI provider timed out or was unreachable.', 'ai_timeout_or_network');
        }

        if (! $response->successful()) {
            throw new AiGatewayUnavailableException("AI provider returned HTTP {$response->status()}.", 'ai_http_'.$response->status());
        }

        $rawText = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($rawText) || trim($rawText) === '') {
            throw new AiGatewayUnavailableException('AI provider returned empty candidate text.', 'ai_empty_response');
        }

        $decoded = json_decode($rawText, true);
        if (! is_array($decoded)) {
            throw new AiGatewayUnavailableException('AI provider returned non-JSON structured output.', 'ai_malformed_json');
        }

        $toolCalls = [];
        foreach ((array) ($decoded['tool_calls'] ?? []) as $call) {
            if (is_array($call) && is_string($call['name'] ?? null)) {
                $toolCalls[] = [
                    'name' => trim($call['name']),
                    'arguments' => is_array($call['arguments'] ?? null) ? $call['arguments'] : [],
                ];
            }
        }

        return new AiGenerationResponse(
            replyText: is_string($decoded['reply_text'] ?? null) ? trim($decoded['reply_text']) : null,
            intent: is_string($decoded['intent'] ?? null) ? trim($decoded['intent']) : 'general',
            handoffRequested: (bool) ($decoded['handoff_requested'] ?? false),
            handoffReason: is_string($decoded['handoff_reason'] ?? null) ? trim($decoded['handoff_reason']) : null,
            toolCalls: $toolCalls,
        );
    }

    /** @return array<string, mixed> */
    private function buildPayload(AiGenerationRequest $request): array
    {
        $contextJson = json_encode([
            'policy_version' => $request->policyVersion,
            'refund_policy' => $request->refundPolicyText,
            'delivery_summary' => $request->deliverySummary,
            'catalog' => $request->catalogSnapshot,
            'allowed_tools' => $request->allowedTools,
            'recent_messages' => $request->recentMessages,
        ], JSON_UNESCAPED_UNICODE);

        $system = 'You are a grounded sales assistant. Never invent products, prices, discounts, stock, or refund approvals. Never verify payments. Return strict JSON: {"reply_text":string|null,"intent":string,"handoff_requested":bool,"handoff_reason":string|null,"tool_calls":[{"name":string,"arguments":object}]}.';

        return [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => "CONTEXT:\n{$contextJson}\n\nCUSTOMER:\n{$request->customerMessage}"]],
            ]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.1],
        ];
    }
}
