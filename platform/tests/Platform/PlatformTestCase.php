<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Conversations\Turns\ConversationTurns;
use App\Application\Conversations\Turns\TurnQueue;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeGemini;
use Tests\Support\FakeMeta;
use Tests\TestCase;

/**
 * The schema is migrated once per process and every table is emptied before each test. A test that changes the schema
 * is noticed by its statements, and the next test migrates again. MigrationCycleTest runs the real migrations both ways.
 */
abstract class PlatformTestCase extends TestCase
{
    private static bool $schemaIsReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        $driver = DB::connection()->getDriverName();
        $this->assertSame('mysql', $driver, 'Platform tests MUST run on MySQL 8.4 or MariaDB 10.11; SQLite alone is insufficient.');

        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        $minimum = str_contains($version, 'MariaDB') ? '10.11' : '8.4';
        $this->assertTrue(version_compare($version, $minimum, '>='), "Expected MySQL >= 8.4 or MariaDB >= 10.11, got {$version}");

        if (self::$schemaIsReady) {
            $this->emptyTables();
        } else {
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$schemaIsReady = true;
        }

        // Nothing leaves this computer, whatever a test does with the settings.
        Http::preventStrayRequests()->allowStrayRequests(['http://127.0.0.1:*']);

        DB::listen(function (QueryExecuted $query): void {
            if (preg_match('/^\s*(create|alter|drop|rename|truncate)\b/i', $query->sql) === 1) {
                self::$schemaIsReady = false;
            }
        });
    }

    /** A server in the place of Meta that knows no page yet. */
    protected function fakeMeta(): FakeMeta
    {
        $meta = FakeMeta::fresh();
        config()->set('meta.test_url', $meta->url);

        return $meta;
    }

    /** A server in the place of Gemini. */
    protected function fakeGemini(): FakeGemini
    {
        $gemini = FakeGemini::fresh();
        config()->set('assistant.gemini_test_url', $gemini->url);

        return $gemini;
    }

    /** As the setup page does it: the shop then uses this provider only. */
    protected function giveAiKey(int $tenantId, int $shopId, string $key = 'fake-ai-key-0000000001', string $provider = 'gemini'): void
    {
        $shop = ['tenant_id' => $tenantId, 'shop_id' => $shopId];
        AiProviderConfig::query()->where($shop)->update(['is_active' => false]);
        AiProviderConfig::query()->updateOrCreate($shop + ['provider' => $provider], ['encrypted_api_key' => $key, 'is_active' => true]);
    }

    /** IDs are not reset, so no test can rely on a row being number 1. */
    private function emptyTables(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            foreach (Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
                if ($table !== 'migrations') {
                    DB::table($table)->delete();
                }
            }
        });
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
            'status' => 'active', 'connection' => 'confirmed', 'encrypted_credentials' => "fake-token-{$suffix}", 'subscribed_at' => now(),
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
            'idempotency_key' => "idem-{$suffix}", 'subtotal' => '850.00', 'delivery_charge' => '0.00', 'cod_fee' => '0.00', 'grand_total' => '850.00', 'due_amount' => '850.00',
            'payment_method' => 'cod', 'customer_name' => "Cust {$suffix}", 'normalized_phone' => '+8801711000001', 'delivery_address' => 'Dhaka',
        ]);

        return compact('tenant', 'shop', 'user', 'membership', 'source', 'product', 'variant', 'channel', 'customer', 'identity', 'conversation', 'order');
    }

    /** @param  array<string, mixed>  $extra */
    protected function person(string $name, array $extra = []): User
    {
        return User::query()->create(['name' => $name, 'email' => "{$name}@example.test", 'password' => 'secret1234', ...$extra]);
    }

    /** @param  list<int>  $shopIds */
    protected function member(int $tenantId, string $name, string $role, string $scopeType = 'tenant', array $shopIds = []): TenantMembership
    {
        $membership = TenantMembership::query()->create([
            'tenant_id' => $tenantId, 'user_id' => $this->person($name)->id, 'role' => $role, 'scope_type' => $scopeType,
        ]);
        foreach ($shopIds as $shopId) {
            MembershipShopScope::query()->create(['tenant_id' => $tenantId, 'membership_id' => $membership->id, 'shop_id' => $shopId]);
        }

        return $membership;
    }

    protected function signIn(User $user, ?int $tenantId = null): static
    {
        $this->flushSession();
        $this->actingAs($user);

        return $tenantId === null ? $this : $this->withSession(['active_tenant_id' => $tenantId]);
    }

    /**
     * The only way into a team: an invitation from $inviter that $user opens and accepts. Ends signed in as $user.
     *
     * @param  array<string, mixed>  $access
     */
    protected function inviteAndAccept(User $inviter, int $tenantId, User $user, array $access): void
    {
        $link = $this->signIn($inviter, $tenantId)
            ->postJson('/merchant/invitations', ['email' => $user->email, ...$access])->assertCreated()->json('link');

        $this->signIn($user)->post('/invitation', ['token' => parse_url($link, PHP_URL_FRAGMENT)])->assertRedirect('/invitation');
        $this->postJson('/invitation/accept')->assertOk()->assertJsonPath('tenant_id', $tenantId);
    }

    /**
     * The AI answers this chat now, in the way it does in production, without the webhook in front of it.
     *
     * @return array{outcome: string, message: ?Message}
     */
    protected function aiAnswers(Conversation $conversation): array
    {
        config()->set(['messaging.auto_reply' => 'ai', 'messaging.quiet_seconds' => 0]);
        app(TurnQueue::class)->mark($conversation->fresh());
        $outcome = app(ConversationTurns::class)->answer((int) $conversation->id);

        return ['outcome' => $outcome, 'message' => $outcome === 'reply_saved' ? $conversation->messages()->where('role', 'assistant')->latest('id')->first() : null];
    }

    /** Changes when any row in any table is added, removed or changed. */
    protected function databaseChecksum(): string
    {
        $tables = Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false);

        return (string) json_encode(DB::select('CHECKSUM TABLE `'.implode('`, `', $tables).'`'));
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
