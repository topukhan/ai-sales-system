<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class TeamMembershipController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function index(): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        $items = TenantMembership::query()
            ->where('tenant_id', $tenant->tenantId)
            ->with('shopScopes')
            ->get();

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['required', Rule::in(array_column(Role::cases(), 'value'))],
            'scope_type' => ['required', Rule::in(array_column(ScopeType::cases(), 'value'))],
            'shop_ids' => ['array'],
            'shop_ids.*' => ['integer', 'min:1'],
        ]);

        $role = Role::from((string) $data['role']);
        $scopeType = ScopeType::from((string) $data['scope_type']);
        Gate::authorize('membership.create', [$role]);

        $shopIds = $this->validateScopeInvariants($tenant->tenantId, $role, $scopeType, $data['shop_ids'] ?? []);

        $membership = DB::transaction(function () use ($tenant, $data, $role, $scopeType, $shopIds): TenantMembership {
            $created = TenantMembership::query()->create([
                'tenant_id' => $tenant->tenantId,
                'user_id' => (int) $data['user_id'],
                'role' => $role->value,
                'scope_type' => $scopeType->value,
            ]);

            foreach ($shopIds as $shopId) {
                MembershipShopScope::query()->create([
                    'tenant_id' => $tenant->tenantId,
                    'membership_id' => $created->id,
                    'shop_id' => $shopId,
                ]);
            }

            return $created->load('shopScopes');
        });

        return response()->json($membership, 201);
    }

    public function update(Request $request, int $membership): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        $target = TenantMembership::query()
            ->where('id', $membership)
            ->where('tenant_id', $tenant->tenantId)
            ->firstOrFail();

        $data = $request->validate([
            'role' => ['required', Rule::in(array_column(Role::cases(), 'value'))],
            'scope_type' => ['required', Rule::in(array_column(ScopeType::cases(), 'value'))],
            'shop_ids' => ['array'],
            'shop_ids.*' => ['integer', 'min:1'],
        ]);

        $newRole = Role::from((string) $data['role']);
        $newScope = ScopeType::from((string) $data['scope_type']);
        Gate::authorize('membership.manage', [$target, $newRole]);

        $shopIds = $this->validateScopeInvariants($tenant->tenantId, $newRole, $newScope, $data['shop_ids'] ?? []);

        DB::transaction(function () use ($tenant, $target, $newRole, $newScope, $shopIds): void {
            $target->update(['role' => $newRole->value, 'scope_type' => $newScope->value]);
            MembershipShopScope::query()
                ->where('tenant_id', $tenant->tenantId)
                ->where('membership_id', $target->id)
                ->delete();

            foreach ($shopIds as $shopId) {
                MembershipShopScope::query()->create([
                    'tenant_id' => $tenant->tenantId,
                    'membership_id' => $target->id,
                    'shop_id' => $shopId,
                ]);
            }
        });

        return response()->json($target->fresh('shopScopes'));
    }

    public function destroy(int $membership): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        $target = TenantMembership::query()
            ->where('id', $membership)
            ->where('tenant_id', $tenant->tenantId)
            ->firstOrFail();

        Gate::authorize('membership.manage', [$target]);
        $target->delete();

        return response()->json(null, 204);
    }

    /** @param list<int|string> $rawShopIds @return list<int> */
    private function validateScopeInvariants(int $tenantId, Role $role, ScopeType $scopeType, array $rawShopIds): array
    {
        $shopIds = array_values(array_unique(array_map(static fn (int|string $id): int => (int) $id, $rawShopIds)));

        if (($role === Role::Owner || $role === Role::Admin) && $scopeType !== ScopeType::Tenant) {
            abort(422, 'Owner and Admin require tenant scope.');
        }

        if ($scopeType === ScopeType::Tenant) {
            return [];
        }

        if ($scopeType === ScopeType::Shop && count($shopIds) !== 1) {
            abort(422, 'Single-shop Staff requires exactly 1 shop_id.');
        }

        if ($scopeType === ScopeType::MultiShop && count($shopIds) < 1) {
            abort(422, 'Multi-shop Staff requires at least 1 shop_id.');
        }

        $ownedCount = Shop::query()->where('tenant_id', $tenantId)->whereIn('id', $shopIds)->count();
        if ($ownedCount !== count($shopIds)) {
            abort(404);
        }

        return $shopIds;
    }
}
