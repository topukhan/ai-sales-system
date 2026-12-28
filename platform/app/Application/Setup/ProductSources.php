<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Tenancy\Enums\Permission;

final class ProductSources
{
    private const FIELDS = [
        'name' => 'name', 'authority_mode' => 'authority_mode', 'base_url' => 'base_url', 'status' => 'status',
        'encrypted_api_token' => 'api_token', 'encrypted_webhook_secret' => 'webhook_secret',
    ];

    public function __construct(private readonly SetupChange $change) {}

    /** @return list<string> The modes a merchant may choose today. */
    public static function selectableModes(): array
    {
        return config('catalog.external_mode_enabled')
            ? array_column(AuthorityMode::cases(), 'value')
            : [AuthorityMode::Internal->value];
    }

    /** @param  array<string, mixed>  $data */
    public function create(ShopActor $actor, array $data): ProductSource
    {
        return $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $data): ProductSource {
            $source = new ProductSource(['tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId, ...$data]);
            $this->change->save($actor, 'product_source.created', 'product_source', $source, self::FIELDS);

            return $source->fresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(ShopActor $actor, int $sourceId, array $data): ProductSource
    {
        $attributes = array_intersect_key($data, self::FIELDS)
            + SecretInput::change($data, 'api_token', 'encrypted_api_token')
            + SecretInput::change($data, 'webhook_secret', 'encrypted_webhook_secret');

        return $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $sourceId, $attributes): ProductSource {
            $source = ProductSource::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->where('id', $sourceId)->firstOrFail();
            $this->change->save($actor, 'product_source.updated', 'product_source', $source->fill($attributes), self::FIELDS);

            return $source->fresh();
        });
    }
}
