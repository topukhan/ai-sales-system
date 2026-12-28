<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Application\Catalog\CatalogSyncService;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ExternalAuthorityViolationException;
use App\Domain\Catalog\Exceptions\InvalidCatalogPayloadException;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Infrastructure\Catalog\CatalogPayloadNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ProductSourceController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly CatalogSyncService $syncService,
        private readonly AuthoritativeCatalogQueryService $queryService,
        private readonly CatalogPayloadNormalizer $normalizer,
    ) {}

    public function updateSource(Request $request, int $shop, int $source): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$shopContext->shopId]);

        $record = ProductSource::query()
            ->where('id', $source)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:191'],
            'authority_mode' => ['sometimes', 'in:internal,external_api'],
            'base_url' => ['nullable', 'url:https', 'max:255'],
            'api_token' => ['nullable', 'string', 'max:512'],
            'webhook_secret' => ['nullable', 'string', 'max:512'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);

        $updates = array_intersect_key($data, array_flip(['name', 'authority_mode', 'base_url', 'status']));
        if (array_key_exists('api_token', $data)) {
            $updates['encrypted_api_token'] = $data['api_token'];
        }
        if (array_key_exists('webhook_secret', $data)) {
            $updates['encrypted_webhook_secret'] = $data['webhook_secret'];
        }

        $record->update($updates);
        $fresh = $record->fresh();

        return response()->json([
            'id' => $fresh->id,
            'tenant_id' => $fresh->tenant_id,
            'shop_id' => $fresh->shop_id,
            'name' => $fresh->name,
            'authority_mode' => $fresh->authority_mode,
            'base_url' => $fresh->base_url,
            'status' => $fresh->status,
            'has_api_token' => $fresh->getRawOriginal('encrypted_api_token') !== null,
            'has_webhook_secret' => $fresh->getRawOriginal('encrypted_webhook_secret') !== null,
        ]);
    }

    public function pull(Request $request, int $shop, int $source): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$shopContext->shopId]);

        $record = ProductSource::query()
            ->where('id', $source)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        $data = $request->validate(['external_product_id' => ['required', 'string', 'max:191']]);

        try {
            $outcome = $this->syncService->pullFromExternalSource(
                $shopContext->tenantId,
                $shopContext->shopId,
                $record,
                (string) $data['external_product_id'],
            );
        } catch (ExternalAuthorityViolationException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        } catch (ProductSourceUnavailableException) {
            return response()->json(['error' => 'External merchant source unavailable.'], 503);
        }

        return response()->json(['status' => $outcome->status, 'product_id' => $outcome->productId, 'reason' => $outcome->reason]);
    }

    public function syncItem(Request $request, int $shop, int $source): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$shopContext->shopId]);

        $record = ProductSource::query()
            ->where('id', $source)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        try {
            $item = $this->normalizer->normalize($request->all());
            $outcome = $this->syncService->applyExternalUpdate($shopContext->tenantId, $shopContext->shopId, $record, $item);
        } catch (InvalidCatalogPayloadException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (ExternalAuthorityViolationException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json(['status' => $outcome->status, 'product_id' => $outcome->productId, 'reason' => $outcome->reason]);
    }

    public function updateManualAvailability(Request $request, int $shop, int $product): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageCatalog->value, [$shopContext->shopId]);

        $record = Product::query()
            ->where('id', $product)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        $data = $request->validate([
            'availability_status' => ['required', Rule::in(array_column(AvailabilityStatus::cases(), 'value'))],
            'price' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $price = array_key_exists('price', $data) ? number_format((float) $data['price'], 2, '.', '') : null;

        try {
            $updated = $this->syncService->updateManualAvailability(
                $shopContext->tenantId,
                $shopContext->shopId,
                $record,
                AvailabilityStatus::from((string) $data['availability_status']),
                $price,
            );
        } catch (ExternalAuthorityViolationException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json($updated);
    }

    public function showAuthoritativeProduct(int $shop, int $product): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ReadCatalog->value, [$shopContext->shopId]);

        try {
            $item = $this->queryService->getAuthoritativeProduct($shopContext->tenantId, $shopContext->shopId, $product);
        } catch (ProductSourceUnavailableException) {
            return response()->json(['error' => 'Authoritative product source unavailable.'], 503);
        }

        if ($item === null) {
            abort(404);
        }

        return response()->json([
            'external_product_id' => $item->externalProductId,
            'name' => $item->name,
            'price' => $item->price,
            'source_type' => $item->sourceType,
            'availability_status' => $item->availabilityStatus->value,
            'stock_count' => $item->stockCount,
            'source_version' => $item->sourceVersion,
        ]);
    }
}
