<?php

declare(strict_types=1);

namespace App\Http\Middleware\Tenancy;

use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Context\ShopContext;
use App\Domain\Tenancy\Models\Shop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResolveShopContext
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantContext = $this->contextStore->requireTenant();
        $rawShopId = $request->route('shop');

        if (! is_numeric($rawShopId) || (int) $rawShopId <= 0) {
            abort(404);
        }

        $shop = Shop::query()
            ->where('id', (int) $rawShopId)
            ->where('tenant_id', $tenantContext->tenantId)
            ->first();

        // Fail closed with 404 (no existence leak) for cross-tenant OR unassigned sibling shop.
        if ($shop === null || ! $tenantContext->canAccessShop((int) $shop->id)) {
            abort(404);
        }

        $this->contextStore->setShop(new ShopContext($tenantContext->tenantId, (int) $shop->id));
        $request->attributes->set('active_shop', $shop);

        return $next($request);
    }
}
