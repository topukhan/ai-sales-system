<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Audit\AuditedTransaction;
use App\Application\Tenancy\TenantContextResolver;
use App\Application\Tenancy\TenantLock;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\Shop;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/** Every change to a shop's setup: one transaction for the change and its audit row, one change at a time per shop. */
final class SetupChange
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly TenantLock $tenantLock,
        private readonly TenantContextResolver $contexts,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    /**
     * Locks the shop and reads the person's rights again: they may have been taken away since the request began.
     *
     * @template T
     *
     * @param  Closure(?Shop): T  $work  Loads what it changes itself, because it may run again after a deadlock.
     * @return T
     *
     * @throws AuthorizationException
     */
    public function run(ShopActor $actor, Permission $permission, Closure $work): mixed
    {
        return $this->transaction->run(function () use ($actor, $permission, $work): mixed {
            // Both locks come before the first plain read, so that every read sees what the change before this one saved.
            $this->tenantLock->shared($actor->tenantId);
            $shop = $actor->shopId === null
                ? null
                : Shop::query()->where('id', $actor->shopId)->where('tenant_id', $actor->tenantId)->lockForUpdate()->firstOrFail();

            $context = $this->contexts->resolve($actor->tenantId, $actor->userId);
            if ($context === null || ! $this->authorizer->allows($context, $permission, $actor->shopId)) {
                throw new AuthorizationException;
            }

            return $work($shop);
        });
    }

    /**
     * Saves the model with an audit row that names the changed fields, never their values. Does nothing when none
     * of the fields changed.
     *
     * @param  array<string, string>  $fields  The columns to compare and the name each has in the audit row.
     * @param  array<string, mixed>  $alongside  Values to store only together with a real change.
     * @param  array<string, mixed>  $metadata  More for the audit row.
     */
    public function save(ShopActor $actor, string $event, string $subjectType, Model $model, array $fields, array $alongside = [], array $metadata = []): void
    {
        $dirty = $model->exists ? $model->getDirty() : array_filter($model->getAttributes(), static fn (mixed $value): bool => $value !== null);
        $changed = array_values(array_intersect_key($fields, $dirty));
        if ($changed === []) {
            return;
        }

        $model->fill($alongside)->save();
        $this->audit($actor, $event, $subjectType, $model, ['changed_fields' => $changed] + $metadata);
    }

    /** @param  array<string, mixed>  $metadata */
    public function audit(ShopActor $actor, string $event, string $subjectType, Model $model, array $metadata): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: $actor->tenantId,
            event: $event,
            subjectType: $subjectType,
            subjectId: (int) $model->getKey(),
            actorUserId: $actor->userId,
            shopId: $actor->shopId ?? ($model instanceof Shop ? (int) $model->id : null),
            metadata: $metadata,
        ));
    }
}
