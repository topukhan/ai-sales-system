<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Setup\ShopActor;
use App\Application\Setup\ShopDetails;
use App\Domain\Catalog\Models\Product;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ShopAccessController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly ShopDetails $shops,
    ) {}

    public function storeShop(Request $request): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageShop->value);

        // The tenant comes from the session and the slug from the server. Either one in the request is ignored.
        $data = $request->validate(['name' => ['required', 'string', 'max:191']]);

        return response()->json($this->shops->create(new ShopActor($tenant->tenantId, $tenant->userId), $data['name']), 201);
    }

    public function showShop(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ReadCatalog->value, [$shopContext->shopId]);

        return response()->json($request->attributes->get('active_shop'));
    }

    public function updateShop(Request $request): JsonResponse
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageShop->value, [$actor->shopId]);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'timezone' => ['sometimes', 'required', 'timezone:all'],
        ]);

        return response()->json($this->shops->update($actor, $data));
    }

    public function indexProducts(): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ReadCatalog->value, [$shopContext->shopId]);

        $products = Product::query()
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->get();

        return response()->json(['data' => $products]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageCatalog->value, [$shopContext->shopId]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'price' => ['required', 'numeric', 'min:0'],
        ]);

        // Server-bound tenant_id + shop_id only; forged client IDs are ignored.
        $product = Product::query()->create([
            'tenant_id' => $shopContext->tenantId,
            'shop_id' => $shopContext->shopId,
            'name' => $data['name'],
            'price' => number_format((float) $data['price'], 2, '.', ''),
        ]);

        return response()->json($product, 201);
    }
}
