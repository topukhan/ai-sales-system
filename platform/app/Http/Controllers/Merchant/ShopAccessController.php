<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Setup\ShopActor;
use App\Application\Setup\ShopDetails;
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
}
