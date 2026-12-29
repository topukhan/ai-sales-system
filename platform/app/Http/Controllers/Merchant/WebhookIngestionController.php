<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Channels\Inbound\InboundWebhooks;
use App\Application\Channels\Inbound\MessengerWebhook;
use App\Application\Channels\Inbound\WhatsAppWebhook;
use App\Application\Channels\MerchantSyncIngestion;
use App\Application\Messaging\SettingWarning;
use App\Application\Messaging\WorkFailed;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Inbound\ChannelEvents;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

final class WebhookIngestionController extends Controller
{
    public function __construct(private readonly InboundWebhooks $webhooks, private readonly MerchantSyncIngestion $merchantSync) {}

    public function verifyMessenger(Request $request): Response
    {
        return $this->verifyHubChallenge($request, 'META_VERIFY_TOKEN', config('webhooks.meta_verify_token'));
    }

    public function verifyWhatsApp(Request $request): Response
    {
        return $this->verifyHubChallenge($request, 'WHATSAPP_VERIFY_TOKEN', config('webhooks.whatsapp_verify_token'));
    }

    public function ingestMessenger(Request $request): JsonResponse
    {
        return $this->ingest($request, 'messenger', MessengerWebhook::read(...));
    }

    public function ingestWhatsApp(Request $request): JsonResponse
    {
        return $this->ingest($request, 'whatsapp', WhatsAppWebhook::read(...));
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

        $result = $this->merchantSync->ingest($source, $rawBody, $payload);
        $httpStatus = (int) ($result['http_status'] ?? 200);
        unset($result['http_status']);

        return response()->json($result, $httpStatus);
    }

    /**
     * 200 only once everything is saved. After any other answer the channel sends the webhook again.
     *
     * @param  Closure(array<array-key, mixed>): list<ChannelEvents>  $read
     */
    private function ingest(Request $request, string $channelType, Closure $read): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Malformed JSON payload.'], 400);
        }

        try {
            $counts = $this->webhooks->receive($channelType, $rawBody, $read($payload));
        } catch (Throwable $e) {
            report(WorkFailed::during("Saving a {$channelType} webhook", $e));

            return response()->json(['error' => 'The webhook could not be saved. Send it again.'], 500);
        }

        return response()->json(['status' => 'accepted', ...$counts]);
    }

    private function verifyHubChallenge(Request $request, string $setting, mixed $expectedToken): Response
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($mode === 'subscribe' && is_string($expectedToken) && $expectedToken !== '' && hash_equals($expectedToken, $token)) {
            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        SettingWarning::log((string) $expectedToken === ''
            ? "{$setting} is not set, so Meta cannot confirm the webhook address."
            : "Somebody asked to confirm the webhook address with a wrong token. If it was Meta, the token there is not the one in {$setting}.");

        return response('Forbidden', 403);
    }
}
