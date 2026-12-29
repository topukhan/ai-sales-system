<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Enums\Permission;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class DeliveryAreas
{
    private const FIELDS = ['name' => 'name', 'charge' => 'charge', 'is_active' => 'is_active'];

    public function __construct(private readonly SetupChange $change) {}

    /** @param  array<string, mixed>  $data */
    public function create(ShopActor $actor, array $data): DeliveryZone
    {
        return $this->write($actor, 'delivery_zone.created', $data, fn (): DeliveryZone => new DeliveryZone([
            'tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId,
        ]));
    }

    /** @param  array<string, mixed>  $data */
    public function update(ShopActor $actor, int $zoneId, array $data): DeliveryZone
    {
        return $this->write($actor, 'delivery_zone.updated', $data, fn (): DeliveryZone => $this->find($actor, $zoneId));
    }

    /** Orders keep the name and charge they were made with, so nothing else has to change. */
    public function remove(ShopActor $actor, int $zoneId): void
    {
        $this->change->run($actor, Permission::ManageShopPoliciesAndPricing, function () use ($actor, $zoneId): void {
            $zone = $this->find($actor, $zoneId);
            $zone->delete();
            $this->change->audit($actor, 'delivery_zone.removed', 'delivery_zone', $zone, ['changed_fields' => [], 'name' => $zone->name]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(): DeliveryZone  $load
     */
    private function write(ShopActor $actor, string $event, array $data, Closure $load): DeliveryZone
    {
        if (array_key_exists('charge', $data)) {
            $data['charge'] = MoneyAmount::normalise($data['charge']);
        }

        try {
            return $this->change->run($actor, Permission::ManageShopPoliciesAndPricing, function () use ($actor, $event, $data, $load): DeliveryZone {
                $zone = $load()->fill($data);
                $this->change->save($actor, $event, 'delivery_zone', $zone, self::FIELDS);

                return $zone->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This shop already has a delivery area with this name.']);
        }
    }

    private function find(ShopActor $actor, int $zoneId): DeliveryZone
    {
        return DeliveryZone::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->where('id', $zoneId)->firstOrFail();
    }
}
