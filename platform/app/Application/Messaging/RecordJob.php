<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Jobs\JobTenantContext;
use App\Domain\Tenancy\Jobs\Middleware\EnsureJobTenantContext;
use App\Domain\Tenancy\Jobs\TenantAwareJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A job about one database row. The queue sees only the ID, never a tenant or what a customer wrote.
 *
 * It runs once: what was not finished is still marked in the row, and `messages:sweep` hands it out again.
 */
abstract class RecordJob implements ShouldQueue, TenantAwareJob
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    final public function __construct(public readonly int $recordId)
    {
        $this->onQueue((string) config('webhooks.queue', 'default'));
    }

    abstract protected function table(): string;

    public function jobTenantContext(): JobTenantContext
    {
        $row = DB::table($this->table())->where('id', $this->recordId)->firstOrFail(['tenant_id', 'shop_id']);

        return new JobTenantContext((int) $row->tenant_id, (int) $row->shop_id, $this->table(), (string) Str::uuid(), $this->table(), $this->recordId);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new EnsureJobTenantContext(app(ContextStore::class))];
    }
}
