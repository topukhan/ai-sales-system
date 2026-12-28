<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Channels\WebhookIngestionService;
use App\Domain\Catalog\Models\ProductSource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class WebhookIngestionController extends Controller
{
    public function __construct(private readonly WebhookIngestionService $ingestionService) {}

    public function verifyMessenger(Request $request): Response
    {
        return $this->verifyHubChallenge($request, config('webhooks.meta_verify_token'));
    }

    public function verifyWhatsApp(Request $request): Response
    {
        return $this->verifyHubChallenge($request, config('webhooks.whatsapp_verify_token'));
    }

    public function ingestMessenger(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Malformed JSON payload.'], 400);
        }

        $stats = $this->ingestionService->ingestMessenger($rawBody, $payload);

        return response()->json(['status' => 'accepted', ...$stats], $stats['queued'] > 0 ? 202 : 200);
    }

    public function ingestWhatsApp(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Malformed JSON payload.'], 400);
        }

        $stats = $this->ingestionService->ingestWhatsApp($rawBody, $payload);

        return response()->json(['status' => 'accepted', ...$stats], $stats['queued'] > 0 ? 202 : 200);
    }

    public function ingestMerchantSync(Request $request): JsonResponse
    {
        /** @var ProductSource|null $source */
        $source = $request->attributes->get('verified_product_source');
        if (! $source instanceof ProductSource) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Malformed JSON payload.'], 400);
        }

        $result = $this->ingestionService->ingestMerchantSync($source, $rawBody, $payload);
        $httpStatus = (int) ($result['http_status'] ?? 200);
        unset($result['http_status']);

        return response()->json($result, $httpStatus);
    }

    private function verifyHubChallenge(Request $request, mixed $expectedToken): Response
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($mode === 'subscribe' && is_string($expectedToken) && $expectedToken !== '' && hash_equals($expectedToken, $token)) {
            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }
}
