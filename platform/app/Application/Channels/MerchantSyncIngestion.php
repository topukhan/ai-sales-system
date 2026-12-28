<?php

declare(strict_types=1);

namespace App\Application\Channels;

use App\Application\Channels\Jobs\ProcessMerchantSyncWebhookJob;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\WebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

final class MerchantSyncIngestion
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function ingest(ProductSource $source, string $rawBody, array $payload): array
    {
        if ($source->status !== 'active') {
            return ['http_status' => 409, 'status' => 'rejected_inactive_source'];
        }

        if ($source->authority_mode !== AuthorityMode::ExternalApi->value) {
            AuditLog::query()->create([
                'tenant_id' => $source->tenant_id,
                'shop_id' => $source->shop_id,
                'actor_type' => 'system',
                'event' => 'sync.rejected_internal_mode',
                'subject_type' => 'product_source',
                'subject_id' => $source->id,
                'metadata' => ['source' => 'merchant_webhook'],
            ]);

            return ['http_status' => 409, 'status' => 'rejected_internal_mode'];
        }

        $eventId = trim((string) ($payload['external_event_id'] ?? ''));
        if ($eventId === '' || strlen($eventId) > 191) {
            return ['http_status' => 422, 'status' => 'missing_external_event_id'];
        }

        try {
            $event = WebhookEvent::query()->create([
                'tenant_id' => $source->tenant_id,
                'shop_id' => $source->shop_id,
                'product_source_id' => $source->id,
                'event_source' => 'merchant_sync',
                'external_event_id' => $eventId,
                'verification_status' => 'verified',
                'status' => 'received',
                'payload_hash' => hash('sha256', $rawBody),
                'received_at' => now(),
            ]);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['http_status' => 200, 'status' => 'ignored_duplicate'];
            }
            throw $e;
        }

        // Strip any untrusted tenant/shop keys before passing item payload to worker.
        unset($payload['tenant_id'], $payload['shop_id']);

        ProcessMerchantSyncWebhookJob::dispatch(
            tenantId: (int) $source->tenant_id,
            shopId: (int) $source->shop_id,
            productSourceId: (int) $source->id,
            webhookEventId: (int) $event->id,
            payload: $payload,
            correlationId: (string) Str::uuid(),
        )->onQueue((string) config('webhooks.queue', 'default'));

        return ['http_status' => 202, 'status' => 'queued', 'webhook_event_id' => (int) $event->id];
    }
}
