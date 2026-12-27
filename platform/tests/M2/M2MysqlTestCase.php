<?php

declare(strict_types=1);

namespace Tests\M2;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class M2MysqlTestCase extends TestCase
{
    /** @var list<string> */
    protected const BASE_MIGRATIONS = [
        'database/migrations/0001_01_01_000000_create_users_table.php',
        'database/migrations/0001_01_01_000001_create_cache_table.php',
        'database/migrations/0001_01_01_000002_create_jobs_table.php',
        'database/migrations/m2',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $driver = DB::connection()->getDriverName();
        $this->assertSame('mysql', $driver, 'M2 schema tests MUST run on MySQL 8.4; SQLite alone is insufficient.');

        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        $this->assertTrue(version_compare($version, '8.0.0', '>='), "Expected MySQL >= 8.0, got {$version}");

        Artisan::call('migrate:fresh', ['--path' => self::BASE_MIGRATIONS, '--force' => true]);
    }

    /** @return array<string, mixed> */
    protected function seedTenantFixture(string $suffix): array
    {
        $tenant = Tenant::query()->create(['name' => "Tenant {$suffix}", 'slug' => "tenant-{$suffix}"]);
        $shop = Shop::query()->create(['tenant_id' => $tenant->id, 'name' => "Shop {$suffix}", 'slug' => "shop-{$suffix}"]);
        $user = User::query()->create(['name' => "Owner {$suffix}", 'email' => "owner-{$suffix}@example.test", 'password' => 'secret1234']);
        $membership = TenantMembership::query()->create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'scope_type' => 'tenant',
        ]);
        $source = ProductSource::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => "Src {$suffix}", 'authority_mode' => 'external_api',
        ]);
        $product = Product::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_source_id' => $source->id, 'name' => "Prod {$suffix}", 'price' => '850.00',
        ]);
        $variant = ProductVariant::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id, 'name' => "Size L {$suffix}", 'price' => '850.00',
        ]);
        $channel = Channel::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'type' => 'messenger', 'name' => "Page {$suffix}", 'external_identifier' => "page-{$suffix}",
        ]);
        $customer = Customer::query()->create([
            'tenant_id' => $tenant->id, 'normalized_phone' => '+8801711000001', 'display_name' => "Cust {$suffix}",
        ]);
        $identity = ChannelIdentity::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'channel_id' => $channel->id,
            'external_user_id' => "psid-{$suffix}", 'customer_id' => $customer->id, 'link_status' => 'verified',
        ]);
        $conversation = Conversation::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'channel_id' => $channel->id,
            'channel_identity_id' => $identity->id, 'customer_id' => $customer->id,
        ]);
        $order = Order::query()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'conversation_id' => $conversation->id, 'customer_id' => $customer->id,
            'idempotency_key' => "idem-{$suffix}", 'subtotal' => '850.00', 'grand_total' => '850.00', 'due_amount' => '850.00',
            'payment_method' => 'cod', 'customer_name' => "Cust {$suffix}", 'normalized_phone' => '+8801711000001', 'delivery_address' => 'Dhaka',
        ]);

        return compact('tenant', 'shop', 'user', 'membership', 'source', 'product', 'variant', 'channel', 'customer', 'identity', 'conversation', 'order');
    }

    protected function assertMysqlError(int $expectedCode, callable $callback, string $label): void
    {
        try {
            $callback();
            $this->fail("Expected MySQL error {$expectedCode} for [{$label}], but query succeeded.");
        } catch (QueryException $e) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            $this->assertSame($expectedCode, $driverCode, "Case [{$label}] threw driver code {$driverCode}: {$e->getMessage()}");
        }
    }
}
