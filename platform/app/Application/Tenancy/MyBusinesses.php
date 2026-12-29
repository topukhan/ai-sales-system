<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;

/** What one person belongs to and may open. */
final class MyBusinesses
{
    public function __construct(private readonly TenantContextResolver $contexts) {}

    /** @return list<array{id: int, name: string, role: string}> */
    public function of(int $userId): array
    {
        return TenantMembership::query()->where('user_id', $userId)->with('tenant')->orderBy('tenant_id')->get()
            ->map(static fn (TenantMembership $membership): array => [
                'id' => (int) $membership->tenant_id, 'name' => (string) $membership->tenant->name, 'role' => (string) $membership->role,
            ])->all();
    }

    /**
     * The business to show: the chosen one while the person still belongs to it, or else their only one.
     *
     * @param  list<array{id: int, name: string, role: string}>  $businesses
     */
    public function active(int $userId, mixed $chosenId, array $businesses): ?TenantContext
    {
        $ids = array_column($businesses, 'id');
        $id = in_array((int) $chosenId, $ids, true) ? (int) $chosenId : (count($ids) === 1 ? $ids[0] : null);

        return $id === null ? null : $this->contexts->resolve($id, $userId);
    }

    /** @return list<array{id: int, name: string}> */
    public function shops(TenantContext $context): array
    {
        return Shop::query()->where('tenant_id', $context->tenantId)->orderBy('id')->get(['id', 'name'])
            ->filter(static fn (Shop $shop): bool => $context->canAccessShop((int) $shop->id))
            ->map(static fn (Shop $shop): array => ['id' => (int) $shop->id, 'name' => (string) $shop->name])
            ->values()->all();
    }
}
