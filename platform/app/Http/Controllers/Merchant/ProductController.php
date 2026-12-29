<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Catalog\ProductSearch;
use App\Application\Catalog\ProductWriter;
use App\Application\Setup\MoneyAmount;
use App\Application\Setup\ShopActor;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ExternalAuthorityViolationException;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductCode;
use App\Domain\Catalog\ProductRules;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Infrastructure\Catalog\ProductStore;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The products of one shop: their page, their list, adding and changing them. */
final class ProductController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore, private readonly ProductStore $store) {}

    public function page(Request $request): View
    {
        $shopId = $this->contextStore->requireShop()->shopId;
        Gate::authorize(Permission::ReadCatalog->value, [$shopId]);
        $shop = $request->attributes->get('active_shop');

        return view('merchant.products', ['shopName' => (string) $shop->name, 'props' => [
            'shopId' => $shopId,
            'shopName' => (string) $shop->name,
            'currency' => (string) $shop->currency,
            'canManage' => Gate::allows(Permission::ManageCatalog->value, [$shopId]),
        ]]);
    }

    public function index(Request $request, ProductSearch $search): JsonResponse
    {
        $shop = $this->contextStore->requireShop();
        Gate::authorize(Permission::ReadCatalog->value, [$shop->shopId]);

        $data = $request->validate(['q' => ['nullable', 'string', 'max:200'], 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $found = $search->forMerchant($shop->tenantId, $shop->shopId, (string) ($data['q'] ?? ''), (int) ($data['page'] ?? 1));
        $external = $this->store->externalSources($shop->tenantId, $shop->shopId);

        return response()->json([
            'data' => $found['products']->map(fn (Product $product): array => self::shown($product, $external))->all(),
            'meta' => ['total' => $found['total'], 'page' => $found['page'], 'last_page' => $found['last_page']],
        ]);
    }

    public function store(Request $request, ProductWriter $writer): JsonResponse
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageCatalog->value, [$actor->shopId]);

        // The shop comes from the server. A tenant or shop in the request is ignored.
        $product = $writer->create($actor, $request->validate(self::rules(['required'])));

        return response()->json(self::shown($product, []), 201);
    }

    public function update(Request $request, ProductWriter $writer, int $shop, int $product): JsonResponse
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageCatalog->value, [$actor->shopId]);

        try {
            $updated = $writer->update($actor, $product, $request->validate(self::rules(['sometimes', 'required'])));
        } catch (ExternalAuthorityViolationException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json(self::shown($updated, []));
    }

    /**
     * @param  list<string>  $needed
     * @return array<string, list<mixed>>
     */
    private static function rules(array $needed): array
    {
        return [
            'name' => [...$needed, 'string', 'max:'.ProductRules::NAME_MAXIMUM, 'not_regex:/[\r\n]/'],
            'price' => [...$needed, new MoneyAmount],
            'sku' => ['nullable', 'string', 'max:'.ProductCode::MAXIMUM, 'not_regex:/[\r\n]/'],
            'description' => ['nullable', 'string', 'max:'.ProductRules::DESCRIPTION_MAXIMUM],
            'is_active' => ['boolean'],
            'availability' => [Rule::enum(AvailabilityStatus::class)],
        ];
    }

    /**
     * @param  list<int>  $external
     * @return array<string, mixed>
     */
    private static function shown(Product $product, array $external): array
    {
        return [
            ...$product->withoutRelations()->toArray(),
            'availability' => $product->availability?->status,
            'editable' => ! in_array((int) $product->product_source_id, $external, true),
        ];
    }
}
