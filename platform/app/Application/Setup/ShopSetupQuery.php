<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Ai\AiProviders;
use App\Application\Channels\ConnectionText;
use App\Application\Messaging\Heartbeats;
use App\Domain\Channels\Models\Channel;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\SecretPreview;

/** Everything the setup page shows about one shop. Secrets leave this class only as a preview. */
final class ShopSetupQuery
{
    public function __construct(
        private readonly SetupStatus $status,
        private readonly AiKey $aiKey,
        private readonly AiProviders $providers,
        private readonly Heartbeats $heartbeats,
    ) {}

    /** @return array<string, mixed> */
    public function for(Shop $shop): array
    {
        [$tenantId, $shopId] = [(int) $shop->tenant_id, (int) $shop->id];

        return [
            'shop' => $shop->only(['id', 'name', 'timezone', 'currency']),
            'policy' => $this->policy($tenantId, $shopId),
            'delivery_zones' => DeliveryZone::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->orderBy('id')->get()
                ->map(self::zone(...))->all(),
            'channels' => Channel::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->orderBy('id')->get()
                ->map(self::channel(...))->all(),
            'ai_key' => [...$this->aiKey->preview($tenantId, $shopId), 'model' => $this->aiKey->model($tenantId, $shopId)],
            'ai_providers' => $this->providers->all(),
            'ai_failure' => AiFailureText::of($shop),
            'status' => $this->status->for($tenantId, $shopId),
            'server_problems' => $this->heartbeats->problems(),
        ];
    }

    /** @return array<string, mixed> */
    public static function zone(DeliveryZone $zone): array
    {
        return $zone->only(['id', 'name', 'charge', 'is_active']);
    }

    /** @return array<string, mixed> */
    public static function channel(Channel $channel): array
    {
        return [
            ...$channel->only(['id', 'type', 'name', 'external_identifier', 'status']),
            'access_token' => SecretPreview::of($channel->encrypted_credentials),
            'connection' => $channel->connection->value,
            'connection_label' => ConnectionText::state($channel),
            'problem' => ConnectionText::problem($channel),
        ] + ($channel->type === 'website' ? self::website($channel) : [])
            + ($channel->type === 'whatsapp' ? ['account_id' => $channel->config_json['account_id'] ?? null] : []);
    }

    /** @return array{allowed_addresses: list<string>, embed_code: string} */
    private static function website(Channel $channel): array
    {
        return [
            'allowed_addresses' => array_values((array) ($channel->config_json['allowed_addresses'] ?? [])),
            'embed_code' => '<script src="'.url('/chat-widget.js').'" data-widget="'.e($channel->external_identifier).'" async></script>',
        ];
    }

    /** @return array<string, mixed> */
    private function policy(int $tenantId, int $shopId): array
    {
        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first()
            ?? new ShopPolicy(['cod_enabled' => true]);

        return array_combine(ShopPolicySettings::FIELDS, array_map($policy->getAttribute(...), ShopPolicySettings::FIELDS));
    }
}
