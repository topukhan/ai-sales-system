<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Tenancy\TeamMembershipService;
use App\Domain\Tenancy\Access\AccessGrant;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Exceptions\TeamChangeRejectedException;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** People join only by accepting an invitation, see TeamInvitationController. */
final class TeamMembershipController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly TeamMembershipService $team,
    ) {}

    public function index(): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        return response()->json([
            'data' => TenantMembership::query()->where('tenant_id', $tenant->tenantId)->with(['shopScopes', 'user:id,name,email'])->orderBy('id')->get(),
        ]);
    }

    public function update(Request $request, int $membership): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        $data = $request->validate([
            'role' => ['required', Rule::enum(Role::class)],
            'scope_type' => ['required', Rule::enum(ScopeType::class)],
            'shop_ids' => ['array'],
            'shop_ids.*' => ['integer', 'min:1'],
        ]);

        try {
            $grant = AccessGrant::of(Role::from($data['role']), ScopeType::from($data['scope_type']), $data['shop_ids'] ?? []);
            $updated = $this->team->changeAccess($tenant->tenantId, $tenant->userId, $membership, $grant);
        } catch (TeamChangeRejectedException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($updated);
    }

    public function destroy(int $membership): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        try {
            $this->team->remove($tenant->tenantId, $tenant->userId, $membership);
        } catch (TeamChangeRejectedException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(null, 204);
    }
}
