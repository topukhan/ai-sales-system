<?php

declare(strict_types=1);

namespace App\Http\Middleware\Tenancy;

use App\Application\Tenancy\TenantContextResolver;
use App\Domain\Tenancy\Context\ContextStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResolveTenantContext
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly TenantContextResolver $contexts,
    ) {}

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

        // Read again on every request, so a changed or removed membership counts from the next request on.
        $context = $this->contexts->resolve((int) $sessionTenantId, (int) $user->id);
        if ($context === null) {
            abort(403, 'Unauthorized tenant context.');
        }

        $this->contextStore->setTenant($context);

        try {
            return $next($request);
        } finally {
            $this->contextStore->clear();
        }
    }
}
