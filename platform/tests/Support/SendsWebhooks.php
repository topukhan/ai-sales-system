<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use Illuminate\Testing\TestResponse;

/** Webhooks as Meta sends them: JSON with a signature over the raw body. */
trait SendsWebhooks
{
    protected const APP_SECRET = 'fake-app-secret';

    /** @param  array<string, mixed>  $payload */
    protected function webhook(string $channelType, array $payload): TestResponse
    {
        config()->set(['webhooks.meta_app_secret' => self::APP_SECRET, 'webhooks.whatsapp_app_secret' => self::APP_SECRET]);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', "/webhooks/{$channelType}", [], [], [], self::signedHeaders($body), $body);
    }

    /** @return array<string, string> */
    public static function signedHeaders(string $body): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET),
        ];
    }

    /**
     * @param  array<array-key, mixed>  ...$events  Entries of "messaging".
     * @return array<string, mixed>
     */
    protected static function page(string $pageId, mixed ...$events): array
    {
        return ['object' => 'page', 'entry' => [['id' => $pageId, 'messaging' => $events]]];
    }

    /**
     * @param  array<string, mixed>  $message  Replaces or adds to the fields of the message.
     * @return array<string, mixed>
     */
    protected static function says(string $sender, string $mid, string $text = 'Hello', array $message = [], ?int $atMs = null): array
    {
        return ['sender' => ['id' => $sender], 'timestamp' => $atMs ?? now()->getTimestampMs(), 'message' => $message + ['mid' => $mid, 'text' => $text]];
    }

    /** Runs a job as a worker does, with the check of its tenant around it. */
    protected function runThroughMiddleware(object $job): void
    {
        $middleware = new EnsureJobTenantContext(app(ContextStore::class));
        $middleware->handle($job, fn (object $j) => app()->call([$j, 'handle']));
    }
}
