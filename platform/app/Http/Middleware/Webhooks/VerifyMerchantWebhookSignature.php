<?php

declare(strict_types=1);

namespace App\Http\Middleware\Webhooks;

use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Services\HmacSignatureVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyMerchantWebhookSignature
{
    public function __construct(private readonly HmacSignatureVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $rawSourceId = (string) $request->route('productSource', '');
        if (! ctype_digit($rawSourceId) || (int) $rawSourceId <= 0) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        $source = ProductSource::query()->find((int) $rawSourceId);
        if ($source === null) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        $secret = $source->encrypted_webhook_secret;
        $rawBody = (string) $request->getContent();
        $timestamp = $request->header('X-Webhook-Timestamp');
        $signature = $request->header('X-Hub-Signature-256');
        $maxSkew = max(1, (int) config('webhooks.replay_window_seconds', 300));

        if (! is_string($secret) || ! $this->verifier->verifyTimestampedSha256($rawBody, $timestamp, $signature, $secret, $maxSkew)) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        $request->attributes->set('verified_product_source', $source);

        return $next($request);
    }
}
