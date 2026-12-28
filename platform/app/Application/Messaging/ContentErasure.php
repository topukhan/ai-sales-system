<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\WebhookEvent;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Erases the encrypted content of finished webhook events. The rows stay, because their IDs recognise repeats.
 *
 * An event that is still to be processed is never touched: its message would be lost before anybody saw it.
 */
final class ContentErasure
{
    private const BATCH = 500;

    public function __construct(private readonly MessagingSettings $settings) {}

    /** @return int How many events lost their content because their time is over. */
    public function eraseExpired(): int
    {
        $expired = fn (): Builder => $this->withContent()->where(function (Builder $either): void {
            foreach ([WebhookEvent::PROCESSED => $this->settings->keepProcessedDays(), WebhookEvent::FAILED_PERMANENT => $this->settings->keepFailedDays()] as $status => $days) {
                $either->orWhere(static fn (Builder $one): Builder => $one->where('status', $status)->where('processed_at', '<=', now()->subDays($days)));
            }
        });

        $erased = 0;
        foreach ($expired()->distinct()->pluck('tenant_id') as $tenantId) {
            $erased += $this->erase((int) $tenantId, $expired, 'time_over');
        }

        return $erased;
    }

    /** @return array{erased: int, unfinished: int} Unfinished events keep their content. Ask again once they are done. */
    public function eraseTenant(int $tenantId): array
    {
        $finished = fn (): Builder => $this->withContent()->whereIn('status', [WebhookEvent::PROCESSED, WebhookEvent::FAILED_PERMANENT]);
        $erased = $this->erase($tenantId, $finished, 'requested');

        return ['erased' => $erased, 'unfinished' => $this->withContent()->where('tenant_id', $tenantId)->count()];
    }

    /** @return Builder<WebhookEvent> */
    private function withContent(): Builder
    {
        return WebhookEvent::query()->whereNotNull('content_stored_at');
    }

    /**
     * Each batch and its audit row are one transaction, so the audit log never counts more or less than was erased.
     *
     * @param  Closure(): Builder<WebhookEvent>  $which
     */
    private function erase(int $tenantId, Closure $which, string $reason): int
    {
        $total = 0;
        do {
            $erased = DB::transaction(function () use ($tenantId, $which, $reason): int {
                $ids = $which()->where('tenant_id', $tenantId)->orderBy('id')->limit(self::BATCH)->lockForUpdate()->pluck('id');
                if ($ids->isEmpty()) {
                    return 0;
                }

                WebhookEvent::query()->whereKey($ids)->update(['encrypted_content' => null, 'content_stored_at' => null]);
                AuditLog::record(new AuditEntry($tenantId, 'webhook.content_erased', 'tenant', $tenantId, null, metadata: ['events' => $ids->count(), 'reason' => $reason]));

                return $ids->count();
            }, 3);
            $total += $erased;
        } while ($erased === self::BATCH);

        return $total;
    }
}
