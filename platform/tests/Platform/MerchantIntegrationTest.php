<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Infrastructure\Catalog\CatalogPayloadNormalizer;
use App\Infrastructure\Catalog\HttpExternalProductSourceAdapter;
use App\Infrastructure\Catalog\InternalProductSourceAdapter;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

class MerchantIntegrationTest extends PlatformTestCase
{
    public function test_d1_internal_merchant_uses_our_db_and_rejects_external_sync_409(): void
    {
        $a = $this->seedTenantFixture('int');
        $internalSource = ProductSource::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'name' => 'No Website DB', 'authority_mode' => 'internal',
        ]);
        $product = Product::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'product_source_id' => $internalSource->id, 'name' => 'Panjabi', 'price' => '850.00',
        ]);

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);

        // Manual status update succeeds without fabricating stock_count
        $this->patchJson("/merchant/shops/{$a['shop']->id}/products/{$product->id}/availability", [
            'availability_status' => 'low_stock', 'price' => 900,
        ])->assertOk();

        $this->getJson("/merchant/shops/{$a['shop']->id}/catalog/{$product->id}")
            ->assertOk()
            ->assertJsonPath('price', '900.00')
            ->assertJsonPath('source_type', 'status')
            ->assertJsonPath('availability_status', 'low_stock')
            ->assertJsonPath('stock_count', null);

        // OS-06: INTERNAL shop rejects external sync & pull with 409 + audit
        $this->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$internalSource->id}/sync", [
            'external_product_id' => 'ext-1', 'name' => 'Panjabi', 'price' => 500, 'stock_count' => 9,
        ])->assertStatus(409);
        $this->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$internalSource->id}/pull", [
            'external_product_id' => 'ext-1',
        ])->assertStatus(409);

        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'sync.rejected_internal_mode')->exists());

        // Internal adapter fails closed on unknown product (never fabricates)
        $this->expectException(ProductSourceUnavailableException::class);
        (new InternalProductSourceAdapter)->fetchProduct($internalSource, 'nonexistent-999');
    }

    public function test_d1_external_api_pull_masks_credentials_and_blocks_manual_overwrite_422(): void
    {
        $a = $this->seedTenantFixture('ext');
        $secretToken = 'merchant-live-secret-token-xyz';

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);

        // Configure HTTPS base_url + encrypted token; response masks credentials
        $cfg = $this->putJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}", [
            'base_url' => 'https://merchant.example.test/api',
            'api_token' => $secretToken,
            'webhook_secret' => 'whsec-fake-123',
        ])->assertOk();
        $cfg->assertJsonPath('has_api_token', true)->assertJsonPath('has_webhook_secret', true);
        $this->assertStringNotContainsString($secretToken, $cfg->getContent());
        $this->assertStringNotContainsString('whsec-fake-123', $cfg->getContent());

        // Reject insecure http:// URL
        $this->putJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}", [
            'base_url' => 'http://insecure.example.test/api',
        ])->assertUnprocessable();

        Http::fake([
            'https://merchant.example.test/api/products/sku-100' => Http::response([
                'external_product_id' => 'sku-100',
                'name' => 'Silk Panjabi',
                'price' => 1450,
                'stock_count' => 4,
                'source_version' => 1,
                'occurred_at' => '2026-12-27T08:00:00Z',
            ], 200),
        ]);

        $pull = $this->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}/pull", [
            'external_product_id' => 'sku-100',
        ])->assertOk()->assertJsonPath('status', 'applied');

        Http::assertSent(fn (HttpClientRequest $req): bool => $req->hasHeader('Authorization', "Bearer {$secretToken}")
            && $req->url() === 'https://merchant.example.test/api/products/sku-100');

        $productId = (int) $pull->json('product_id');
        $this->getJson("/merchant/shops/{$a['shop']->id}/catalog/{$productId}")
            ->assertOk()
            ->assertJsonPath('name', 'Silk Panjabi')
            ->assertJsonPath('price', '1450.00')
            ->assertJsonPath('availability_status', 'low_stock')
            ->assertJsonPath('stock_count', 4);

        // OS-06: EXTERNAL_API rejects manual dashboard overwrite with 422
        $this->patchJson("/merchant/shops/{$a['shop']->id}/products/{$productId}/availability", [
            'availability_status' => 'out_of_stock',
        ])->assertUnprocessable();

        $this->assertSame(4, AvailabilityRecord::query()->where('product_id', $productId)->value('stock_count'));
    }

    public function test_flow_c_stale_event_guard_version_authoritative_and_clock_skew_never_rejects_higher_version(): void
    {
        $a = $this->seedTenantFixture('stale');
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id]);

        $url = "/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}/sync";

        // Apply version 5 at 10:00Z
        $r1 = $this->postJson($url, [
            'external_product_id' => 'v-prod', 'name' => 'Jacket', 'price' => 1200,
            'stock_count' => 10, 'source_version' => 5, 'occurred_at' => '2026-12-27T10:00:00Z',
        ])->assertOk()->assertJsonPath('status', 'applied');
        $pid = (int) $r1->json('product_id');

        // OS-09: Stale version 4 and equal version 5 rejected without overwriting
        $this->postJson($url, [
            'external_product_id' => 'v-prod', 'name' => 'Old', 'price' => 100,
            'stock_count' => 99, 'source_version' => 4, 'occurred_at' => '2026-12-27T12:00:00Z',
        ])->assertOk()->assertJsonPath('status', 'ignored_stale');
        $this->postJson($url, [
            'external_product_id' => 'v-prod', 'name' => 'Dup', 'price' => 200,
            'stock_count' => 88, 'source_version' => 5, 'occurred_at' => '2026-12-27T12:05:00Z',
        ])->assertOk()->assertJsonPath('status', 'ignored_stale');

        $this->assertSame('1200.00', Product::query()->findOrFail($pid)->price);
        $this->assertSame(10, AvailabilityRecord::query()->where('product_id', $pid)->value('stock_count'));
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'sync.stale_ignored')->exists());

        // Flow C clock-skew rule: higher version 6 with OLDER occurred_at (09:00Z) MUST apply!
        $this->postJson($url, [
            'external_product_id' => 'v-prod', 'name' => 'Jacket v6', 'price' => 1350,
            'stock_count' => 7, 'source_version' => 6, 'occurred_at' => '2026-12-27T09:00:00Z',
        ])->assertOk()->assertJsonPath('status', 'applied');

        $this->assertSame('1350.00', Product::query()->findOrFail($pid)->price);
        $this->assertSame(7, AvailabilityRecord::query()->where('product_id', $pid)->value('stock_count'));

        // Unversioned event cannot overwrite a versioned record
        $this->postJson($url, [
            'external_product_id' => 'v-prod', 'name' => 'Unversioned', 'price' => 50,
            'stock_count' => 1, 'occurred_at' => '2026-12-27T15:00:00Z',
        ])->assertOk()->assertJsonPath('status', 'ignored_stale');

        // Separate unversioned product: occurred_at fallback drops older & applies newer
        $r2 = $this->postJson($url, [
            'external_product_id' => 'ts-prod', 'name' => 'Cap', 'price' => 300,
            'stock_count' => 12, 'occurred_at' => '2026-12-27T10:00:00Z',
        ])->assertOk()->assertJsonPath('status', 'applied');
        $tsPid = (int) $r2->json('product_id');

        $this->postJson($url, [
            'external_product_id' => 'ts-prod', 'name' => 'Cap Old', 'price' => 100,
            'stock_count' => 1, 'occurred_at' => '2026-12-27T09:59:59Z',
        ])->assertOk()->assertJsonPath('status', 'ignored_stale');
        $this->assertSame('300.00', Product::query()->findOrFail($tsPid)->price);

        $this->postJson($url, [
            'external_product_id' => 'ts-prod', 'name' => 'Cap New', 'price' => 350,
            'stock_count' => 8, 'occurred_at' => '2026-12-27T10:01:00Z',
        ])->assertOk()->assertJsonPath('status', 'applied');
        $this->assertSame('350.00', Product::query()->findOrFail($tsPid)->price);
    }

    public function test_external_api_retry_timeout_malformed_fail_closed_with_zero_secret_leaks(): void
    {
        $a = $this->seedTenantFixture('fail');
        $secretToken = 'super-secret-api-token-999';
        $a['source']->update([
            'base_url' => 'https://retry.example.test/api',
            'encrypted_api_token' => $secretToken,
        ]);

        // Transient 503 then 200 succeeds via retry
        Http::fake([
            'https://retry.example.test/api/products/p-retry' => Http::sequence()
                ->push(['error' => 'temp down'], 503)
                ->push([
                    'external_product_id' => 'p-retry', 'name' => 'Retry Item', 'price' => 420,
                    'stock_count' => 8, 'source_version' => 1,
                ], 200),
        ]);

        $adapter = new HttpExternalProductSourceAdapter(new CatalogPayloadNormalizer, timeoutSeconds: 2, maxRetries: 2, retrySleepMs: 1);
        $item = $adapter->fetchProduct($a['source']->fresh(), 'p-retry');
        $this->assertSame('420.00', $item->price);
        $this->assertSame(8, $item->stockCount);

        // Persistent timeout / ConnectionException -> fails closed (503) + sanitized audit (zero token/body)
        Http::swap(new Factory);
        Http::fake(function () use ($secretToken): never {
            throw new ConnectionException("Timeout with {$secretToken}");
        });

        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}/pull", [
                'external_product_id' => 'p-down',
            ])->assertStatus(503);

        // Malformed payload (missing price) -> fails closed (503), zero invented price
        Http::swap(new Factory);
        Http::fake([
            'https://retry.example.test/api/products/p-bad' => Http::response([
                'external_product_id' => 'p-bad', 'name' => 'No Price',
            ], 200),
        ]);
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}/pull", [
                'external_product_id' => 'p-bad',
            ])->assertStatus(503);

        $audits = AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'sync.fetch_failed')->get();
        $errorCodes = $audits->pluck('metadata.error_code')->all();
        $this->assertContains('timeout_or_network_product', $errorCodes);
        $this->assertContains('invalid_payload', $errorCodes);
        $this->assertStringNotContainsString($secretToken, (string) json_encode($audits->toArray()));
        $this->assertFalse(Product::query()->where('external_product_id', 'p-down')->exists());
        $this->assertFalse(Product::query()->where('external_product_id', 'p-bad')->exists());
    }

    public function test_authoritative_query_fails_closed_and_enforces_tenant_and_staff_isolation(): void
    {
        $a = $this->seedTenantFixture('isoa');
        $b = $this->seedTenantFixture('isob');
        $shop2 = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Shop 2', 'slug' => 'iso-shop-2']);

        $a['source']->update(['base_url' => 'https://live.example.test/api', 'encrypted_api_token' => 'tok-iso']);
        $a['product']->update(['external_product_id' => 'live-1']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
            'source_type' => 'count', 'status' => 'in_stock', 'stock_count' => 10,
            'last_source_version' => 1, 'synced_at' => now()->subHours(2),
        ]);

        // Cross-tenant & unknown products return null (AI never invents)
        $query = app(AuthoritativeCatalogQueryService::class);
        $this->assertNull($query->getAuthoritativeProduct($a['tenant']->id, $a['shop']->id, $b['product']->id));
        $this->assertNull($query->getAuthoritativeProduct($a['tenant']->id, $a['shop']->id, 999999));

        // Stale external product refreshes live; if merchant API is 503, fails closed (503, zero stale/fabricated fallback)
        Http::swap(new Factory);
        Http::fake(['https://live.example.test/api/products/live-1' => Http::response([], 503)]);
        $this->actingAs($a['user'])->withSession(['active_tenant_id' => $a['tenant']->id])
            ->getJson("/merchant/shops/{$a['shop']->id}/catalog/{$a['product']->id}")->assertStatus(503);

        // Live refresh returning is_active=false hides product immediately (404)
        Http::swap(new Factory);
        Http::fake([
            'https://live.example.test/api/products/live-1' => Http::response([
                'external_product_id' => 'live-1', 'name' => 'Removed', 'price' => 850,
                'stock_count' => 0, 'is_active' => false, 'source_version' => 2,
            ], 200),
        ]);
        $this->getJson("/merchant/shops/{$a['shop']->id}/catalog/{$a['product']->id}")->assertNotFound();

        // Inactive ProductSource rejects pull with 409 before any outbound HTTP call
        $a['source']->update(['status' => 'inactive']);
        $this->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}/pull", [
            'external_product_id' => 'live-1',
        ])->assertStatus(409);

        // Tenant A cannot touch Tenant B ProductSource (404)
        $this->putJson("/merchant/shops/{$a['shop']->id}/product-sources/{$b['source']->id}", [
            'base_url' => 'https://hijack.example.test',
        ])->assertNotFound();

        // Staff(shop=shop1) denied 403 on source credentials/pull/sync & 404 on unassigned shop2
        $staff = User::query()->create(['name' => 'Staff ISO', 'email' => 'staff-iso@example.test', 'password' => 'secret1234']);
        $mem = TenantMembership::query()->create([
            'tenant_id' => $a['tenant']->id, 'user_id' => $staff->id, 'role' => 'staff', 'scope_type' => 'shop',
        ]);
        MembershipShopScope::query()->create([
            'tenant_id' => $a['tenant']->id, 'membership_id' => $mem->id, 'shop_id' => $a['shop']->id,
        ]);

        $this->actingAs($staff)->withSession(['active_tenant_id' => $a['tenant']->id]);
        $this->putJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}", ['name' => 'Hack'])->assertForbidden();
        $this->postJson("/merchant/shops/{$a['shop']->id}/product-sources/{$a['source']->id}/pull", ['external_product_id' => 'live-1'])->assertForbidden();
        $this->getJson("/merchant/shops/{$shop2->id}/catalog/{$a['product']->id}")->assertNotFound();
    }
}
