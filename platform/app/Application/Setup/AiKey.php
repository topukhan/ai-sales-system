<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Ai\AiProviders;
use App\Application\Ai\ShopAiHealth;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\SecretPreview;

/** The merchant's own AI key. Any key is stored as it is: free or paid makes no difference here. */
final class AiKey
{
    public function __construct(
        private readonly SetupChange $change,
        private readonly AiProviders $providers,
        private readonly ShopAiHealth $health,
    ) {}

    /** @param  array<string, mixed>  $data  The provider saved here is the one the shop uses from now on. */
    public function update(ShopActor $actor, array $data): void
    {
        $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $data): void {
            $shop = ['tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId];
            $config = AiProviderConfig::query()->firstOrNew([...$shop, 'provider' => $data['provider']]);

            if ($data['remove_api_key'] ?? false) {
                if ($config->delete()) {
                    $this->health->clear($actor->tenantId, $actor->shopId);
                    $this->change->audit($actor, 'ai_key.removed', 'ai_provider_config', $config, ['changed_fields' => ['api_key']]);
                }

                return;
            }

            $config->fill(['is_active' => true, ...SecretInput::change($data, 'api_key', 'encrypted_api_key')]);
            if (array_key_exists('model', $data)) {
                $config->model = $data['model'];
            }
            $hadAnother = AiProviderConfig::query()->where($shop)->where('provider', '!=', $data['provider'])
                ->where('is_active', true)->update(['is_active' => false]) > 0;
            // The audit row names the provider only when the shop changed it.
            $fields = ['encrypted_api_key' => 'api_key', 'model' => 'model'] + ($hadAnother ? ['is_active' => 'provider'] : []);
            $rotated = $config->isDirty('encrypted_api_key') ? ['rotated_at' => now()] : [];
            // What failed with the old settings says nothing about the new ones.
            if ($config->isDirty(['encrypted_api_key', 'model']) || $hadAnother) {
                $this->health->clear($actor->tenantId, $actor->shopId);
            }
            $this->change->save($actor, 'ai_key.saved', 'ai_provider_config', $config, $fields, $rotated);
        });
    }

    /** @return array{provider: string, is_set: bool, last_four: ?string} */
    public function preview(int $tenantId, int $shopId, ?string $provider = null): array
    {
        $config = $this->saved($tenantId, $shopId, $provider);

        return ['provider' => $config->provider ?? $provider ?? $this->providers->names()[0], ...SecretPreview::of($config?->encrypted_api_key)];
    }

    /** The model the merchant entered, or null for the default. */
    public function model(int $tenantId, int $shopId): ?string
    {
        return $this->saved($tenantId, $shopId, null)?->model;
    }

    /** Without a provider: the one the shop uses. */
    private function saved(int $tenantId, int $shopId, ?string $provider): ?AiProviderConfig
    {
        return AiProviderConfig::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->whereIn('provider', $provider === null ? $this->providers->names() : [$provider])
            ->orderByDesc('is_active')->orderByDesc('id')->first();
    }
}
