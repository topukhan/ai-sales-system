<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Slug;

final class ShopDetails
{
    private const FIELDS = ['name' => 'name', 'timezone' => 'timezone'];

    public function __construct(private readonly SetupChange $change) {}

    public function create(ShopActor $actor, string $name): Shop
    {
        return $this->change->run($actor, Permission::ManageShop, function () use ($actor, $name): Shop {
            $shop = new Shop(['tenant_id' => $actor->tenantId, 'name' => $name, 'slug' => Slug::from($name)]);
            $this->change->save($actor, 'shop.created', 'shop', $shop, self::FIELDS);

            return $shop->fresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(ShopActor $actor, array $data): Shop
    {
        return $this->change->run($actor, Permission::ManageShop, function (?Shop $shop) use ($actor, $data): Shop {
            $this->change->save($actor, 'shop.updated', 'shop', $shop->fill($data), self::FIELDS);

            return $shop;
        });
    }
}
