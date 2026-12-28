<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TenantController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function switchTenant(Request $request): JsonResponse
    {
        $data = $request->validate(['tenant_id' => ['required', 'integer', 'min:1']]);

        $membership = TenantMembership::query()
            ->where('tenant_id', (int) $data['tenant_id'])
            ->where('user_id', $request->user()->id)
            ->first();

        if ($membership === null) {
            abort(404);
        }

        $request->session()->put('active_tenant_id', (int) $membership->tenant_id);

        return response()->json(['tenant_id' => (int) $membership->tenant_id, 'role' => $membership->role]);
    }

    public function destroyTenant(): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::TenantTransferOrDelete->value);

        return response()->json(['tenant_id' => $tenant->tenantId, 'authorized' => true]);
    }

    public function auditLogs(): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ReadAuditLogs->value);

        $logs = AuditLog::query()
            ->where('tenant_id', $tenant->tenantId)
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json(['data' => $logs]);
    }
}
