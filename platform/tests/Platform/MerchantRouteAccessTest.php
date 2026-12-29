<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Orders\QuotePricing;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\CatalogImport;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\OrdersByAPerson;

/**
 * Walks the real route list, so a new merchant route is checked from the day it is added: without a request body in
 * cases() the first test fails, and with one the route must refuse everybody it should and change nothing.
 */
class MerchantRouteAccessTest extends PlatformTestCase
{
    use OrdersByAPerson;

    /** Routes where a person outside the shop is still allowed: choosing a business they do belong to. */
    private const OPEN_TO_EVERY_MEMBER = ['POST merchant/tenant/switch'];

    /** Everybody who is signed in may create a business of their own. It never touches another one. */
    private const OPEN_TO_EVERY_PERSON = ['POST merchant/tenants'];

    /** Answers the same to everybody who may enter the shop, whatever the order. */
    private const NEVER_ALLOWED = ['DELETE merchant/shops/{shop}/orders/{order}'];

    private int $round = 0;

    /** @return array<string, array<string, mixed>> A valid body for every merchant route: only access can stop the request. */
    private function cases(array $a): array
    {
        $access = ['role' => 'staff', 'scope_type' => 'tenant'];
        $shop = 'merchant/shops/{shop}';

        return [
            'POST merchant/tenant/switch' => ['tenant_id' => $a['tenant']->id],
            'POST merchant/tenants' => ['name' => 'Mine', 'shop_name' => 'First', 'submission_key' => '5b0c1c3e-9d1f-4d0e-8a53-0f6f3f1f7a10'],
            'DELETE merchant/tenant' => [],
            'GET merchant/audit-logs' => [],
            'GET merchant/memberships' => [],
            'PATCH merchant/memberships/{membership}' => $access,
            'DELETE merchant/memberships/{membership}' => [],
            'GET merchant/invitations' => [],
            'POST merchant/invitations' => ['email' => 'route@example.test'] + $access,
            'DELETE merchant/invitations/{invitation}' => [],
            'POST merchant/shops' => ['name' => 'New'],
            "GET {$shop}" => [],
            "PATCH {$shop}" => ['name' => 'Renamed'],
            "PUT {$shop}/secrets" => ['provider' => 'gemini', 'api_key' => 'fake-key'],
            "GET {$shop}/setup" => [],
            "POST {$shop}/channels" => ['type' => 'website', 'name' => 'Site', 'external_identifier' => 'route-site', 'access_token' => 'fake-token'],
            "PATCH {$shop}/channels/{channel}" => ['access_token' => 'fake-token'],
            "POST {$shop}/delivery-zones" => ['name' => 'Sylhet', 'charge' => '120'],
            "PATCH {$shop}/delivery-zones/{zone}" => ['charge' => '70'],
            "DELETE {$shop}/delivery-zones/{zone}" => [],
            "POST {$shop}/product-sources" => ['name' => 'Source', 'authority_mode' => 'internal'],
            "PUT {$shop}/product-sources/{source}" => ['name' => 'Renamed'],
            "POST {$shop}/product-sources/{source}/pull" => ['external_product_id' => 'sku-1'],
            "POST {$shop}/product-sources/{source}/sync" => ['external_product_id' => 'sku-1', 'name' => 'Shirt', 'price' => '10.00', 'availability_status' => 'in_stock'],
            "PUT {$shop}/policy" => ['refund_policy_text' => '7 days'],
            "GET {$shop}/products" => [],
            "POST {$shop}/products" => ['name' => 'Shirt', 'price' => 10],
            "PATCH {$shop}/products/{product}/availability" => ['availability_status' => 'in_stock'],
            "GET {$shop}/catalog" => [],
            "PATCH {$shop}/products/{product}" => ['name' => 'Renamed'],
            "POST {$shop}/imports" => ['file' => UploadedFile::fake()->createWithContent('p.csv', "code,name,price\nR-1,Cap,1\n")],
            "PUT {$shop}/imports/{import}/columns" => ['columns' => ['sku' => 0, 'name' => 1, 'price' => 2]],
            "POST {$shop}/imports/{import}/save" => ['revision' => 'seen'],
            "GET {$shop}/catalog/{product}" => [],
            "GET {$shop}/inbox" => [],
            "GET {$shop}/inbox/conversations" => [],
            "GET {$shop}/inbox/conversations/{conversation}" => [],
            "PATCH {$shop}/inbox/conversations/{conversation}/assign" => ['assigned_user_id' => null],
            "PATCH {$shop}/inbox/conversations/{conversation}/status" => ['status' => 'human'],
            "POST {$shop}/inbox/conversations/{conversation}/replies" => ['body' => 'Hello'],
            "POST {$shop}/inbox/conversations/{conversation}/questions/{question}/answer" => ['answer' => 'Yes.'],
            "POST {$shop}/inbox/conversations/{conversation}/retry" => [],
            "GET {$shop}/conversations/{conversation}" => [],
            "GET {$shop}/inbox/conversations/{conversation}/order-draft" => [],
            "PUT {$shop}/inbox/conversations/{conversation}/order-draft" => ['customer_name' => 'Rahim'],
            "POST {$shop}/inbox/conversations/{conversation}/order-quotes" => ['send' => false],
            "POST {$shop}/inbox/conversations/{conversation}/orders" => ['quote_id' => $a['quote']->id, 'customer_yes' => 'by phone'],
            "GET {$shop}/claims" => [],
            "POST {$shop}/claims" => ['message_id' => $a['message']->id],
            "POST {$shop}/claims/{claim}/order" => ['order_id' => $a['order']->id],
            "POST {$shop}/claims/{claim}/remove" => ['reason' => 'Not a payment'],
            "GET {$shop}/claims/{claim}/picture" => [],
            "GET {$shop}/order-list" => [],
            "GET {$shop}/orders" => [],
            "GET {$shop}/orders/{order}" => [],
            "POST {$shop}/orders/{order}/confirm" => ['version' => 1],
            "POST {$shop}/orders/{order}/cancel" => ['version' => 1, 'cancellation_reason' => 'Changed mind'],
            "POST {$shop}/orders/{order}/charges" => ['version' => 1, 'delivery_charge' => '60'],
            "POST {$shop}/orders/{order}/payments" => ['method' => 'bkash'],
            "POST {$shop}/orders/{order}/payments/{submission}/verify" => ['verified_amount' => '10'],
            "DELETE {$shop}/orders/{order}" => [],
        ];
    }

    public function test_every_merchant_route_has_a_case(): void
    {
        $this->assertEqualsCanonicalizing($this->merchantRoutes(), array_keys($this->cases($this->business())));
    }

    /** Without this, a wrong address in a case would look like a refusal. */
    public function test_every_case_reaches_its_route_for_the_owner(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $this->withoutVite();

        $refused = [];
        foreach ($this->merchantRoutes() as $route) {
            $a = $this->business();
            $status = $this->send($a['user'], $a['tenant']->id, $route, $a)->getStatusCode();
            $expected = match (true) {
                in_array($route, self::NEVER_ALLOWED, true) => [405],
                str_ends_with($route, '/pull') => [503], // No external shop answers in a test.
                str_ends_with($route, '/charges') => [422], // The order of the fixture has no charge left to fill in.
                default => [200, 201, 204],
            };
            if (! in_array($status, $expected, true)) {
                $refused[$route] = $status;
            }
        }

        $this->assertSame([], $refused);
    }

    public function test_a_member_of_another_business_is_refused_on_every_route(): void
    {
        $a = $this->business();
        $b = $this->business();

        $this->assertRefusedEverywhere($a, function (string $route) use ($a, $b): array {
            if (in_array($route, self::OPEN_TO_EVERY_PERSON, true)) {
                return [];
            }
            $answers = [];
            if ($route !== 'POST merchant/tenant/switch') {
                $answers['session forged to the other business'] = $this->send($b['user'], $a['tenant']->id, $route, $a)->getStatusCode();
            }
            if ($route === 'POST merchant/tenant/switch' || str_contains($route, '{')) {
                $answers['own session, their addresses'] = $this->send($b['user'], $b['tenant']->id, $route, $a)->getStatusCode();
            }
            if (substr_count($route, '{') > 1 && ! in_array($route, self::NEVER_ALLOWED, true)) {
                $answers['own shop, their record inside it'] = $this->send($b['user'], $b['tenant']->id, $route, ['shop' => $b['shop']] + $a)->getStatusCode();
            }

            return $answers;
        });
    }

    public function test_staff_outside_the_shop_are_refused_on_every_route(): void
    {
        $a = $this->business();
        $other = Shop::query()->create(['tenant_id' => $a['tenant']->id, 'name' => 'Other', 'slug' => 'other']);
        $staff = $this->member($a['tenant']->id, 'outside', 'staff', 'shop', [$other->id])->user;

        $this->assertRefusedEverywhere($a, function (string $route) use ($a, $other, $staff): array {
            if (in_array($route, [...self::OPEN_TO_EVERY_MEMBER, ...self::OPEN_TO_EVERY_PERSON], true)) {
                return [];
            }
            $answers = ['the other shop' => $this->send($staff, $a['tenant']->id, $route, $a)->getStatusCode()];
            if (substr_count($route, '{') > 1 && ! in_array($route, self::NEVER_ALLOWED, true)) {
                $answers['own shop, the other shop\'s record inside it'] = $this->send($staff, $a['tenant']->id, $route, ['shop' => $other] + $a)->getStatusCode();
            }

            return $answers;
        });
    }

    /** Staff of the very shop: they may work in it, but not see or change how it is set up. */
    public function test_staff_of_the_shop_are_refused_on_every_setup_route(): void
    {
        $a = $this->business();
        $staff = $this->member($a['tenant']->id, 'inside', 'staff', 'shop', [$a['shop']->id])->user;
        $isSetup = fn (string $route): bool => preg_match('#^(PATCH merchant/shops/\{shop\}|POST merchant/shops|\w+ merchant/shops/\{shop\}/(setup|secrets|channels|delivery-zones|policy|product-sources)\b.*)$#', $route) === 1;
        $this->assertCount(14, array_filter($this->merchantRoutes(), $isSetup));

        $this->assertRefusedEverywhere($a, fn (string $route): array => $isSetup($route)
            ? ['staff of this shop' => $this->send($staff, $a['tenant']->id, $route, $a)->getStatusCode()]
            : [], [403]);
    }

    public function test_a_signed_out_person_is_refused_on_every_route(): void
    {
        $a = $this->business();

        $this->assertRefusedEverywhere($a, fn (string $route): array => ['signed out' => $this->send(null, $a['tenant']->id, $route, $a)->getStatusCode()], [401]);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  callable(string): array<string, int>  $attempts  Status per attempt.
     * @param  list<int>  $refusals
     */
    private function assertRefusedEverywhere(array $a, callable $attempts, array $refusals = [403, 404]): void
    {
        $before = $this->databaseChecksum();
        $problems = [];
        foreach ($this->merchantRoutes() as $route) {
            foreach ($attempts($route) as $attempt => $status) {
                if (! in_array($status, $refusals, true)) {
                    $problems[] = "{$route} ({$attempt}): {$status}";
                }
            }
            if ($this->databaseChecksum() !== $before) {
                $problems[] = "{$route}: changed the database";
                $before = $this->databaseChecksum();
            }
        }

        $this->assertSame([], $problems);
    }

    /** @param  array<string, mixed>  $a */
    private function send(?User $user, int $tenantId, string $route, array $a): mixed
    {
        [$method, $uri] = explode(' ', $route);
        $address = preg_replace_callback('/\{(\w+)\}/', fn (array $match): string => (string) $a[$match[1]]->id, $uri);
        $this->flushSession();
        $this->app->make('auth')->forgetGuards();
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->withSession(['active_tenant_id' => $tenantId])->json($method, "/{$address}", $this->cases($a)[$route] ?? []);
    }

    /** @return array<string, mixed> A business with one record of every kind that appears in an address. */
    private function business(): array
    {
        if ($this->round === 0) {
            Storage::fake('local');
        }
        $suffix = 'route'.(++$this->round);
        $a = $this->seedTenantFixture($suffix);
        $a['membership'] = $this->member($a['tenant']->id, "member-{$suffix}", 'staff');
        // The product belongs to the shop's own list, so it can be edited and ordered. The other source can be synced.
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id, 'status' => 'in_stock',
        ]);
        $a['source'] = ProductSource::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'name' => 'External', 'authority_mode' => 'external_api',
        ]);
        $a['conversation']->update(['handling_mode' => 'human']);
        $message = $a['message'] = Message::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'channel_id' => $a['channel']->id, 'role' => 'customer', 'body' => 'Is it warm?',
        ]);
        $a['question'] = MerchantQuestion::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'message_id' => $message->id, 'question' => 'Is it warm?', 'state' => 'open',
        ]);
        $a['submission'] = OrderPaymentSubmission::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'order_id' => $a['order']->id, 'method' => 'bkash',
        ]);
        // With a stored picture, so that the owner gets it.
        Storage::disk('local')->put("claims/{$suffix}.png", 'picture');
        $a['submission']->update(['image_state' => 'stored', 'image_path' => "claims/{$suffix}.png"]);
        $a['claim'] = $a['submission'];
        $a['zone'] = DeliveryZone::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'name' => 'Dhaka', 'charge' => '60.00',
        ]);
        $a['invitation'] = TenantInvitation::query()->create([
            'tenant_id' => $a['tenant']->id, 'email' => "guest-{$suffix}@example.test", 'role' => 'staff', 'scope_type' => 'tenant', 'shop_ids' => [],
            'token_hash' => hash('sha256', $suffix), 'invited_by_user_id' => $a['user']->id, 'expires_at' => now()->addDay(),
        ]);

        // Confirming needs the customer's yes.
        $this->withCustomerYes($a['order'], $a['user']->id);
        $this->addOrderForm($a);

        $a['import'] = CatalogImport::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'user_id' => $a['user']->id,
            'headers' => ['code', 'name', 'price'], 'rows' => [['line' => 2, 'cells' => ['R-1', 'Cap', '1'], 'problem' => null]],
            'columns' => ['sku' => 0, 'name' => 1, 'price' => 2], 'plan' => [], 'revision' => 'seen',
        ]);

        return $a;
    }

    /** @param  array<string, mixed>  $a  Gets a complete draft and its quote. */
    private function addOrderForm(array &$a): void
    {
        $owner = ['tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id];
        $draft = OrderDraft::query()->create($owner + [
            'version' => 1, 'items' => [['product_id' => $a['product']->id, 'quantity' => 1]], 'customer_name' => 'Buyer',
            'normalized_phone' => '+8801711000009', 'delivery_address' => 'Dhaka',
        ]);
        $facts = app(QuotePricing::class)->facts($draft);
        $a['quote'] = OrderQuote::query()->create($owner + ['draft_version' => 1, 'facts' => $facts, 'result' => OrderQuote::OPEN]);
    }

    /** @return list<string> Such as "GET merchant/shops/{shop}". */
    private function merchantRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RegisteredRoute $route): bool => str_starts_with($route->uri(), 'merchant/'))
            ->flatMap(fn (RegisteredRoute $route): array => array_map(
                fn (string $method): string => "{$method} {$route->uri()}",
                array_diff($route->methods(), ['HEAD']),
            ))
            ->values()
            ->all();
    }
}
