<?php

declare(strict_types=1);

namespace App\Application\Conversations\Jobs;

use App\Application\Conversations\HandoffTimeoutService;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\JobTenantContext;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use App\Domain\Tenancy\Jobs\TenantAwareJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ProcessHandoffTimeoutJob implements ShouldQueue, TenantAwareJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $shopId,
        public readonly int $handoffEpisodeId,
        public readonly string $correlationId,
    ) {}

    public function jobTenantContext(): JobTenantContext
    {
        return new JobTenantContext(
            tenantId: $this->tenantId,
            shopId: $this->shopId,
            source: 'handoff.timeout',
            correlationId: $this->correlationId,
            targetTable: 'handoff_episodes',
            targetEntityId: $this->handoffEpisodeId,
        );
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new EnsureJobTenantContext(app(ContextStore::class))];
    }

    public function handle(HandoffTimeoutService $service): void
    {
        $service->processEpisode($this->tenantId, $this->shopId, $this->handoffEpisodeId);
    }
}
