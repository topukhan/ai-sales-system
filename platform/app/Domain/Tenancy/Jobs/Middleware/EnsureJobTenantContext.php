<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Jobs\Middleware;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Context\ShopContext;
use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Jobs\TenantAwareJob;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class EnsureJobTenantContext
{
    /** @var list<string> */
    private const ALLOWED_TABLES = [
        'shops', 'channels', 'webhook_events', 'product_sources', 'products',
        'conversations', 'handoff_episodes', 'messages', 'orders', 'order_payment_submissions',
    ];

    public function __construct(private readonly ContextStore $contextStore) {}

    public function handle(object $job, callable $next): void
    {
        if (! $job instanceof TenantAwareJob) {
            throw new InvalidArgumentException('Queued job must implement TenantAwareJob.');
        }

        $ctx = $job->jobTenantContext();

        try {
            $shopExists = Shop::query()
                ->where('id', $ctx->shopId)
                ->where('tenant_id', $ctx->tenantId)
                ->exists();

            if (! $shopExists || ! $this->targetEntityMatchesContext($ctx->targetTable, $ctx->targetEntityId, $ctx->tenantId, $ctx->shopId)) {
                $this->recordMismatchAudit($ctx->tenantId, $shopExists ? $ctx->shopId : null, $ctx->source, $ctx->correlationId, $ctx->targetTable, $ctx->targetEntityId);

                return;
            }

            $this->contextStore->setTenant(new TenantContext(
                tenantId: $ctx->tenantId,
                membershipId: 0,
                userId: 0,
                role: Role::Staff,
                scopeType: ScopeType::Shop,
                allowedShopIds: [$ctx->shopId],
            ));
            $this->contextStore->setShop(new ShopContext($ctx->tenantId, $ctx->shopId));

            $next($job);
        } finally {
            $this->contextStore->clear();
        }
    }

    private function targetEntityMatchesContext(?string $table, ?int $entityId, int $tenantId, int $shopId): bool
    {
        if ($table === null || $entityId === null) {
            return true;
        }

        if (! in_array($table, self::ALLOWED_TABLES, true)) {
            return false;
        }

        $query = DB::table($table)->where('id', $entityId)->where('tenant_id', $tenantId);
        if ($table !== 'shops') {
            $query->where('shop_id', $shopId);
        }

        return $query->exists();
    }

    private function recordMismatchAudit(int $tenantId, ?int $shopId, string $source, string $correlationId, ?string $table, ?int $entityId): void
    {
        $tenantExists = DB::table('tenants')->where('id', $tenantId)->exists();
        if (! $tenantExists) {
            return;
        }

        AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'shop_id' => $shopId,
            'actor_type' => 'system',
            'actor_id' => null,
            'event' => 'job.tenant_mismatch',
            'subject_type' => $table,
            'subject_id' => $entityId,
            'metadata' => ['source' => $source, 'correlation_id' => $correlationId],
        ]);
    }
}
