<?php

declare(strict_types=1);

namespace App\Application\Channels\Jobs;

use App\Application\Catalog\CatalogSyncService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Exceptions\ExternalAuthorityViolationException;
use App\Domain\Catalog\Exceptions\InvalidCatalogPayloadException;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\JobTenantContext;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use App\Domain\Tenancy\Jobs\TenantAwareJob;
use App\Infrastructure\Catalog\CatalogPayloadNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessMerchantSyncWebhookJob implements ShouldQueue, TenantAwareJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [5, 15, 60];

    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly int $tenantId,
        public readonly int $shopId,
        public readonly int $productSourceId,
        public readonly int $webhookEventId,
        public readonly array $payload,
        public readonly string $correlationId,
    ) {}

    public function jobTenantContext(): JobTenantContext
    {
        return new JobTenantContext(
            tenantId: $this->tenantId,
            shopId: $this->shopId,
            source: 'webhook.merchant_sync',
            correlationId: $this->correlationId,
            targetTable: 'webhook_events',
            targetEntityId: $this->webhookEventId,
        );
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new EnsureJobTenantContext(app(ContextStore::class))];
    }

    public function handle(CatalogPayloadNormalizer $normalizer, CatalogSyncService $syncService): void
    {
        DB::transaction(function () use ($normalizer, $syncService): void {
            $event = WebhookEvent::query()
                ->where('id', $this->webhookEventId)
                ->where('tenant_id', $this->tenantId)
                ->where('shop_id', $this->shopId)
                ->lockForUpdate()
                ->first();

            if ($event === null || in_array($event->status, ['processed', 'ignored_stale', 'rejected'], true)) {
                return;
            }

            $source = ProductSource::query()
                ->where('id', $this->productSourceId)
                ->where('tenant_id', $this->tenantId)
                ->where('shop_id', $this->shopId)
                ->first();

            if ($source === null) {
                $event->update(['status' => 'rejected', 'error_code' => 'source_not_found', 'processed_at' => now()]);

                return;
            }

            try {
                $item = $normalizer->normalize($this->payload);
                $outcome = $syncService->applyExternalUpdate($this->tenantId, $this->shopId, $source, $item);
            } catch (InvalidCatalogPayloadException) {
                $event->update(['status' => 'rejected', 'error_code' => 'invalid_payload', 'processed_at' => now()]);

                return;
            } catch (ExternalAuthorityViolationException) {
                $event->update(['status' => 'rejected', 'error_code' => 'authority_violation', 'processed_at' => now()]);

                return;
            }

            $event->update([
                'status' => $outcome->status === 'ignored_stale' ? 'ignored_stale' : 'processed',
                'processed_at' => now(),
            ]);
        });
    }

    public function failed(Throwable $exception): void
    {
        WebhookEvent::query()
            ->where('id', $this->webhookEventId)
            ->where('tenant_id', $this->tenantId)
            ->where('shop_id', $this->shopId)
            ->update(['status' => 'failed', 'error_code' => 'job_execution_failed']);

        if (! DB::table('tenants')->where('id', $this->tenantId)->exists()) {
            return;
        }

        AuditLog::query()->create([
            'tenant_id' => $this->tenantId,
            'shop_id' => $this->shopId,
            'actor_type' => 'system',
            'event' => 'webhook.job_failed',
            'subject_type' => 'webhook_event',
            'subject_id' => $this->webhookEventId,
            'metadata' => ['correlation_id' => $this->correlationId, 'error_class' => $exception::class],
        ]);
    }
}
