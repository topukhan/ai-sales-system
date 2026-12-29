<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Channels\Models\Channel;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use App\Domain\Tenancy\Models\Tenant;

/** Puts the shop of cases/shop.php into the database, as a business of its own. */
final class DemoShop
{
    /**
     * @param  string  $kind  "full", or "bare" for a shop whose owner set no delivery area and no policy.
     * @return array{shop: Shop, page: string, token: string}
     */
    public static function create(string $kind): array
    {
        $data = Cases::shop();
        $unique = bin2hex(random_bytes(6));
        $tenant = Tenant::query()->create(['name' => $data['name'], 'slug' => "demo-{$unique}"]);
        $shop = Shop::query()->create(['tenant_id' => $tenant->id, 'name' => $data['name'], 'slug' => "demo-{$unique}"]);
        $of = ['tenant_id' => $tenant->id, 'shop_id' => $shop->id];
        Channel::query()->create($of + [
            'type' => 'messenger', 'name' => 'Demo page', 'external_identifier' => "page-{$unique}", 'status' => 'active',
            'connection' => 'confirmed', 'encrypted_credentials' => "fake-token-{$unique}", 'subscribed_at' => now(),
        ]);
        foreach ($data['products'] as [$name, $price, $availability, $description]) {
            $product = Product::query()->create($of + ['name' => $name, 'price' => $price, 'description' => $description]);
            AvailabilityRecord::query()->create($of + ['product_id' => $product->id, 'source_type' => 'status', 'status' => $availability]);
        }
        if ($kind === 'full') {
            foreach ($data['areas'] as [$name, $charge]) {
                DeliveryZone::query()->create($of + ['name' => $name, 'charge' => $charge, 'is_active' => true]);
            }
            ShopPolicy::query()->create($of + [
                'policy_version' => 1, 'refund_policy_text' => $data['refund'], 'cod_enabled' => true, 'cod_fee' => $data['cod_fee'],
                'free_delivery_enabled' => true, 'free_delivery_threshold' => $data['free_from'],
            ]);
        }

        return ['shop' => $shop, 'page' => "page-{$unique}", 'token' => "fake-token-{$unique}"];
    }
}
