<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\SecretPreview;

/** The merchant's own AI key. Any key is stored as it is: free or paid makes no difference here. */
final class AiKey
{
    /** The providers the application can really talk to. */
    public const PROVIDERS = ['gemini'];

    public function __construct(private readonly SetupChange $change) {}

    /** @param  array<string, mixed>  $data */
    public function update(ShopActor $actor, array $data): void
    {
        $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $data): void {
            $config = AiProviderConfig::query()->firstOrNew(['tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId, 'provider' => $data['provider']]);

            if ($data['remove_api_key'] ?? false) {
                if ($config->delete()) {
                    $this->change->audit($actor, 'ai_key.removed', 'ai_provider_config', $config, ['changed_fields' => ['api_key']]);
                }

                return;
            }

            $config->fill(SecretInput::change($data, 'api_key', 'encrypted_api_key'));
            $this->change->save($actor, 'ai_key.saved', 'ai_provider_config', $config, ['encrypted_api_key' => 'api_key'], ['rotated_at' => now()]);
        });
    }

    /** @return array{provider: string, is_set: bool, last_four: ?string} */
    public function preview(int $tenantId, int $shopId, string $provider = self::PROVIDERS[0]): array
    {
        $config = AiProviderConfig::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('provider', $provider)->first();

        return ['provider' => $provider, ...SecretPreview::of($config?->encrypted_api_key)];
    }
}
