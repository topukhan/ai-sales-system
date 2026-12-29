<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Audit\AuditedTransaction;
use App\Application\Tenancy\TeamMembershipService;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Access\AccessGrant;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\Slug;
use Illuminate\Database\UniqueConstraintViolationException;

/** Creates a business, its first shop and its owner together. */
final class BusinessCreator
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly TeamMembershipService $team,
    ) {}

    /**
     * @param  string  $submissionKey  Made once per form. The same key from the same person gives the same business.
     * @return array{tenant_id: int, shop_id: int, is_new: bool}
     */
    public function create(int $userId, string $name, string $shopName, string $submissionKey): array
    {
        try {
            return $this->transaction->run(fn (): array => $this->insert($userId, $name, $shopName, $submissionKey));
        } catch (UniqueConstraintViolationException $e) {
            return $this->createdBefore($userId, $submissionKey) ?? throw $e;
        }
    }

    /** @return array{tenant_id: int, shop_id: int, is_new: bool} */
    private function insert(int $userId, string $name, string $shopName, string $submissionKey): array
    {
        $tenant = Tenant::query()->create([
            'name' => $name, 'slug' => Slug::from($name), 'created_by_user_id' => $userId, 'creation_key' => $submissionKey,
        ]);
        $shop = Shop::query()->create(['tenant_id' => $tenant->id, 'name' => $shopName, 'slug' => Slug::from($shopName)]);
        $this->team->add((int) $tenant->id, $userId, AccessGrant::of(Role::Owner, ScopeType::Tenant, []));

        AuditLog::record(new AuditEntry(
            tenantId: (int) $tenant->id,
            event: 'tenant.created',
            subjectType: 'tenant',
            subjectId: (int) $tenant->id,
            actorUserId: $userId,
            metadata: ['shop_id' => (int) $shop->id],
        ));

        return ['tenant_id' => (int) $tenant->id, 'shop_id' => (int) $shop->id, 'is_new' => true];
    }

    /** @return array{tenant_id: int, shop_id: int, is_new: bool}|null */
    private function createdBefore(int $userId, string $submissionKey): ?array
    {
        $tenant = Tenant::query()->where('created_by_user_id', $userId)->where('creation_key', $submissionKey)->first();
        if ($tenant === null) {
            return null;
        }
        // The person may have left the business since.
        TenantMembership::query()->where('tenant_id', $tenant->id)->where('user_id', $userId)->firstOrFail();

        return ['tenant_id' => (int) $tenant->id, 'shop_id' => (int) $tenant->shops()->orderBy('id')->firstOrFail()->id, 'is_new' => false];
    }
}
