<?php

declare(strict_types=1);

namespace App\Http\Middleware\Webhooks;

use App\Domain\Channels\Services\HmacSignatureVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyMetaWebhookSignature
{
    public function __construct(private readonly HmacSignatureVerifier $verifier) {}

    public function handle(Request $request, Closure $next, string $channel = 'messenger'): Response
    {
        $secret = $channel === 'whatsapp'
            ? config('webhooks.whatsapp_app_secret')
            : config('webhooks.meta_app_secret');

        $rawBody = (string) $request->getContent();
        $signature = $request->header('X-Hub-Signature-256');

        if (! is_string($secret) || ! $this->verifier->verifySha256($rawBody, $signature, $secret)) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        return $next($request);
    }
}
