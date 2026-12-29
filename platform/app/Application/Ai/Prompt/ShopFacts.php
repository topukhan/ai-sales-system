<?php

declare(strict_types=1);

namespace App\Application\Ai\Prompt;

use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;

/** What the merchant has set. A value that nobody set is told as not set, never as 0. */
final class ShopFacts
{
    private const NOT_SET = 'not set';

    private const NOT_OFFERED = 'not offered';

    /** @return array{facts: array<string, mixed>, policy_version: int} */
    public function for(int $tenantId, int $shopId): array
    {
        $shop = Shop::query()->where('tenant_id', $tenantId)->findOrFail($shopId);
        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first();
        $areas = DeliveryZone::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('is_active', true)->orderBy('id')->get()
            ->map(static fn (DeliveryZone $zone): array => ['area' => $zone->name, 'delivery_charge' => (string) $zone->charge])->all();
        $refund = trim((string) $policy?->refund_policy_text);

        return [
            'facts' => [
                'shop_name' => $shop->name,
                'currency' => $shop->currency,
                'delivery_areas' => $areas === [] ? self::NOT_SET : $areas,
                'cash_on_delivery' => $this->cashOnDelivery($policy),
                'free_delivery' => $this->freeDelivery($policy),
                'refund_policy' => $refund === '' ? self::NOT_SET : $refund,
            ],
            'policy_version' => (int) $policy?->policy_version,
        ];
    }

    /** @return string|array<string, string> */
    private function cashOnDelivery(?ShopPolicy $policy): string|array
    {
        return match (true) {
            $policy === null => self::NOT_SET,
            ! $policy->cod_enabled => self::NOT_OFFERED,
            default => ['available' => 'yes', 'extra_fee' => $policy->cod_fee === null ? self::NOT_SET : (string) $policy->cod_fee],
        };
    }

    /** @return string|array<string, string> */
    private function freeDelivery(?ShopPolicy $policy): string|array
    {
        return match ($policy?->free_delivery_enabled) {
            null => self::NOT_SET,
            false => self::NOT_OFFERED,
            true => ['for_orders_from' => $policy->free_delivery_threshold === null ? self::NOT_SET : (string) $policy->free_delivery_threshold],
        };
    }
}
