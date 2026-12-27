<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiGenerationRequest;
use App\Domain\Ai\Services\AiToolAllowlistValidator;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\Models\ShopPolicy;

final class TenantContextAssembler
{
    public function __construct(private readonly AuthoritativeCatalogQueryService $catalogQuery) {}

    /** @return array{request: AiGenerationRequest, credentials: ?AiCredentials, policy: ?ShopPolicy} */
    public function assemble(int $tenantId, int $shopId, int $conversationId, string $customerMessage, int $historyLimit = 10): array
    {
        $policy = ShopPolicy::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->first();

        $catalogSnapshot = $this->loadAuthoritativeCatalog($tenantId, $shopId);

        $recentMessages = Message::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('conversation_id', $conversationId)
            ->orderByDesc('id')
            ->limit(max(1, min(20, $historyLimit)))
            ->get()
            ->reverse()
            ->values()
            ->map(fn (Message $m): array => ['role' => (string) $m->role, 'body' => (string) $m->body])
            ->all();

        $deliverySummary = $policy !== null
            ? sprintf(
                'cod_enabled=%s; cod_fee=%s; advance_mode=%s; free_delivery_threshold=%s',
                $policy->cod_enabled ? 'true' : 'false',
                (string) ($policy->cod_fee ?? '0.00'),
                (string) ($policy->advance_payment_mode ?? 'none'),
                (string) ($policy->free_delivery_threshold ?? 'none'),
            )
            : 'unconfigured';

        $request = new AiGenerationRequest(
            tenantId: $tenantId,
            shopId: $shopId,
            conversationId: $conversationId,
            customerMessage: $customerMessage,
            policyVersion: (int) ($policy?->policy_version ?? 0),
            refundPolicyText: $policy?->refund_policy_text,
            deliverySummary: $deliverySummary,
            catalogSnapshot: $catalogSnapshot,
            recentMessages: $recentMessages,
            allowedTools: AiToolAllowlistValidator::ALLOWED_TOOLS,
        );

        return [
            'request' => $request,
            'credentials' => $this->resolveCredentials($tenantId, $shopId),
            'policy' => $policy,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function loadAuthoritativeCatalog(int $tenantId, int $shopId): array
    {
        $products = Product::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('is_active', true)
            ->orderBy('id')
            ->limit(50)
            ->get(['id']);

        $items = [];
        foreach ($products as $product) {
            // AuthoritativeCatalogQueryService enforces D1 live refresh & fails closed on external API outage.
            $authItem = $this->catalogQuery->getAuthoritativeProduct($tenantId, $shopId, (int) $product->id);
            if ($authItem !== null) {
                $items[] = [
                    'product_id' => (int) $product->id,
                    'name' => $authItem->name,
                    'price' => $authItem->price,
                    'availability_status' => $authItem->availabilityStatus->value,
                    'source_type' => $authItem->sourceType,
                ];
            }
        }

        return $items;
    }

    private function resolveCredentials(int $tenantId, int $shopId): ?AiCredentials
    {
        $config = AiProviderConfig::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($shopId): void {
                $q->where('shop_id', $shopId)->orWhereNull('shop_id');
            })
            ->orderByRaw('CASE WHEN shop_id IS NULL THEN 1 ELSE 0 END')
            ->first();

        if ($config === null || ! is_string($config->encrypted_api_key) || trim($config->encrypted_api_key) === '') {
            return null;
        }

        return new AiCredentials(
            provider: (string) $config->provider,
            model: (string) ($config->model ?? config('ai.gemini.model', 'gemini-2.5-flash')),
            apiKey: trim($config->encrypted_api_key),
        );
    }
}
