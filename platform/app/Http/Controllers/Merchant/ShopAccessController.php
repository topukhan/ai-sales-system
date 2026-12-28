<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\Channel;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ShopAccessController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function storeShop(Request $request): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageShop->value);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'slug' => ['required', 'string', 'max:191'],
        ]);

        // Server-bound tenant_id only; client-supplied tenant_id is ignored.
        $shop = Shop::query()->create([
            'tenant_id' => $tenant->tenantId,
            'name' => $data['name'],
            'slug' => $data['slug'],
        ]);

        return response()->json($shop, 201);
    }

    public function showShop(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ReadCatalog->value, [$shopContext->shopId]);

        return response()->json($request->attributes->get('active_shop'));
    }

    public function updateShop(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageShop->value, [$shopContext->shopId]);

        $data = $request->validate(['name' => ['required', 'string', 'max:191']]);
        $shop = Shop::query()
            ->where('id', $shopContext->shopId)
            ->where('tenant_id', $shopContext->tenantId)
            ->firstOrFail();

        $shop->update(['name' => $data['name']]);

        return response()->json($shop);
    }

    public function updateSecret(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$shopContext->shopId]);

        $data = $request->validate([
            'provider' => ['required', 'string', 'max:32'],
            'api_key' => ['required', 'string', 'max:512'],
        ]);

        $config = AiProviderConfig::query()->updateOrCreate(
            ['tenant_id' => $shopContext->tenantId, 'shop_id' => $shopContext->shopId, 'provider' => $data['provider']],
            ['encrypted_api_key' => $data['api_key'], 'rotated_at' => now()],
        );

        return response()->json($config);
    }

    public function storeChannel(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$shopContext->shopId]);

        $data = $request->validate([
            'type' => ['required', 'in:website,messenger,whatsapp'],
            'name' => ['required', 'string', 'max:191'],
            'external_identifier' => ['required', 'string', 'max:191'],
        ]);

        $channel = Channel::query()->create([
            'tenant_id' => $shopContext->tenantId,
            'shop_id' => $shopContext->shopId,
            'type' => $data['type'],
            'name' => $data['name'],
            'external_identifier' => $data['external_identifier'],
        ]);

        return response()->json($channel, 201);
    }

    public function storeProductSource(Request $request): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$shopContext->shopId]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'authority_mode' => ['required', 'in:internal,external_api'],
        ]);

        $source = ProductSource::query()->create([
            'tenant_id' => $shopContext->tenantId,
            'shop_id' => $shopContext->shopId,
            'name' => $data['name'],
            'authority_mode' => $data['authority_mode'],
        ]);

        return response()->json($source, 201);
    }

    public function updatePolicy(Request $request): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageShopPoliciesAndPricing->value, [$shopContext->shopId]);

        $data = $request->validate([
            'refund_policy_text' => ['nullable', 'string'],
            'handoff_timeout_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        $policy = DB::transaction(function () use ($tenant, $shopContext, $data): ShopPolicy {
            $existing = ShopPolicy::query()
                ->where('tenant_id', $shopContext->tenantId)
                ->where('shop_id', $shopContext->shopId)
                ->lockForUpdate()
                ->first();

            $nextVersion = $existing !== null ? ((int) $existing->policy_version + 1) : 1;
            $attrs = [
                'policy_version' => $nextVersion,
                'refund_policy_text' => array_key_exists('refund_policy_text', $data) ? $data['refund_policy_text'] : $existing?->refund_policy_text,
                'handoff_timeout_minutes' => array_key_exists('handoff_timeout_minutes', $data) ? $data['handoff_timeout_minutes'] : $existing?->handoff_timeout_minutes,
                'updated_by_user_id' => $tenant->userId,
            ];

            if ($existing === null) {
                $record = ShopPolicy::query()->create([
                    'tenant_id' => $shopContext->tenantId,
                    'shop_id' => $shopContext->shopId,
                    ...$attrs,
                ]);
            } else {
                $existing->update($attrs);
                $record = $existing->fresh();
            }

            AuditLog::query()->create([
                'tenant_id' => $shopContext->tenantId,
                'shop_id' => $shopContext->shopId,
                'actor_type' => 'user',
                'actor_id' => $tenant->userId,
                'event' => 'policy.updated',
                'subject_type' => 'shop_policy',
                'subject_id' => $record->id,
                'metadata' => ['policy_version' => $nextVersion, 'changed_fields' => array_keys($data)],
            ]);

            return $record;
        });

        return response()->json($policy);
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
