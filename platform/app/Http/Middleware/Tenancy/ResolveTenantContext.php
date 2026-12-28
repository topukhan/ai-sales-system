<?php

declare(strict_types=1);

namespace App\Http\Middleware\Tenancy;

use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\TenantMembership;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResolveTenantContext
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        // Strictly server-side session binding; never trust client-supplied tenant_id and never fall back to first().
        $sessionTenantId = $request->session()->get('active_tenant_id');
        if (! is_numeric($sessionTenantId) || (int) $sessionTenantId <= 0) {
            abort(403, 'Tenant context is not selected.');
        }

        $membership = TenantMembership::query()
            ->where('tenant_id', (int) $sessionTenantId)
            ->where('user_id', $user->id)
            ->first();

        if ($membership === null) {
            abort(403, 'Unauthorized tenant context.');
        }

        $role = Role::tryFrom((string) $membership->role);
        $scopeType = ScopeType::tryFrom((string) $membership->scope_type);
        if ($role === null || $scopeType === null) {
            abort(403, 'Invalid membership role or scope.');
        }

        if (($role === Role::Owner || $role === Role::Admin) && $scopeType !== ScopeType::Tenant) {
            abort(403, 'Invalid Owner/Admin scope.');
        }

        $allowedShopIds = [];
        if ($role === Role::Staff && $scopeType !== ScopeType::Tenant) {
            $allowedShopIds = MembershipShopScope::query()
                ->where('tenant_id', $membership->tenant_id)
                ->where('membership_id', $membership->id)
                ->pluck('shop_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all();

            if ($scopeType === ScopeType::Shop && count($allowedShopIds) !== 1) {
                $allowedShopIds = [];
            }
        }

        $this->contextStore->setTenant(new TenantContext(
            tenantId: (int) $membership->tenant_id,
            membershipId: (int) $membership->id,
            userId: (int) $user->id,
            role: $role,
            scopeType: $scopeType,
            allowedShopIds: $allowedShopIds,
        ));

        try {
            return $next($request);
        } finally {
            $this->contextStore->clear();
        }
    }
}
