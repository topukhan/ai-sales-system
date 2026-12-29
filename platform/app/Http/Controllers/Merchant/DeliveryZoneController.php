<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Setup\DeliveryAreas;
use App\Application\Setup\MoneyAmount;
use App\Application\Setup\ShopActor;
use App\Application\Setup\ShopSetupQuery;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class DeliveryZoneController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly DeliveryAreas $areas,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $this->authorizedActor();
        $data = $request->validate(['name' => ['required', 'string', 'max:128'], 'charge' => ['required', new MoneyAmount]]);

        return response()->json(ShopSetupQuery::zone($this->areas->create($actor, $data)), 201);
    }

    public function update(Request $request, int $shop, int $zone): JsonResponse
    {
        $actor = $this->authorizedActor();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:128'],
            'charge' => ['sometimes', 'required', new MoneyAmount],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);

        return response()->json(ShopSetupQuery::zone($this->areas->update($actor, $zone, $data)));
    }

    public function destroy(int $shop, int $zone): JsonResponse
    {
        $this->areas->remove($this->authorizedActor(), $zone);

        return response()->json(null, 204);
    }

    private function authorizedActor(): ShopActor
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageShopPoliciesAndPricing->value, [$actor->shopId]);

        return $actor;
    }
}
