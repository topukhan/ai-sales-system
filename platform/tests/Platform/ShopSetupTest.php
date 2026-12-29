<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** The merchant's own settings: shop details, policy, money and delivery areas. Secrets are in ShopCredentialsTest. */
class ShopSetupTest extends ShopSetupTestCase
{
    public function test_shop_details_can_be_changed(): void
    {
        $this->patchJson($this->shop, ['name' => 'New name', 'timezone' => 'Asia/Kolkata'])->assertOk();

        $this->setupPage()->assertJsonPath('shop.name', 'New name')->assertJsonPath('shop.timezone', 'Asia/Kolkata');
        $this->assertAudited('shop.updated', 'shop', $this->a['shop']->id, ['name', 'timezone']);

        $this->patchJson($this->shop, ['name' => ''])->assertUnprocessable()->assertJsonValidationErrorFor('name');
        $this->patchJson($this->shop, ['timezone' => 'Mars/Base'])->assertUnprocessable()->assertJsonValidationErrorFor('timezone');
    }

    public function test_policy_and_money_are_saved_and_read_back(): void
    {
        $policy = [
            'refund_policy_text' => '7 days', 'handoff_timeout_minutes' => 15, 'cod_enabled' => true, 'cod_fee' => '20.50',
            'free_delivery_enabled' => true, 'free_delivery_threshold' => '2000.00', 'advance_rule' => 'ask', 'advance_amount' => '200.00',
            'payment_accounts' => [['method' => 'bkash', 'type' => 'send_money', 'number' => '01711000001']], 'payment_note' => 'Write your name.',
        ];

        $this->putJson("{$this->shop}/policy", $policy)->assertOk();

        // The database may give the keys of an account back in another order.
        $this->assertSame(Arr::sortRecursive($policy), Arr::sortRecursive($this->setupPage()->json('policy')));
        $this->assertAudited('policy.updated', 'shop_policy', (int) ShopPolicy::query()->sole()->id, array_keys($policy));
    }

    public function test_a_rocket_number_may_have_eleven_or_twelve_digits(): void
    {
        $account = static fn (string $method, string $number): array => ['payment_accounts' => [['method' => $method, 'type' => 'payment', 'number' => $number]]];
        $good = ['01711000001' => '01711000001', '017110000018' => '017110000018', '+880 1711-000001-8' => '017110000018', '০১৭১১০০০০০১৮' => '017110000018'];
        foreach ($good as $typed => $stored) {
            $this->putJson("{$this->shop}/policy", $account('rocket', (string) $typed))->assertOk()->assertJsonPath('payment_accounts.0.number', $stored);
        }
        foreach ([['rocket', '0171100000189'], ['rocket', '0171100001'], ['bkash', '017110000018'], ['nagad', '017110000018']] as [$method, $number]) {
            $this->putJson("{$this->shop}/policy", $account($method, $number))->assertUnprocessable()->assertJsonValidationErrorFor('payment_accounts.0.number');
        }
    }

    public function test_the_audit_row_lists_only_the_fields_that_changed(): void
    {
        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => '7 days', 'cod_fee' => '20'])->assertOk()->assertJsonPath('policy_version', 1);
        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => '7 days', 'cod_fee' => '30'])->assertOk()->assertJsonPath('policy_version', 2);
        $this->assertAudited('policy.updated', 'shop_policy', (int) ShopPolicy::query()->sole()->id, ['cod_fee']);

        // Saving the same values again is not a change.
        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => '7 days', 'cod_fee' => '30.00'])->assertOk()->assertJsonPath('policy_version', 2);
        $this->patchJson($this->shop, ['name' => $this->a['shop']->name])->assertOk();
        $this->assertSame(2, AuditLog::query()->count());
    }

    public function test_a_field_that_is_not_sent_stays_as_it_was(): void
    {
        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => '7 days', 'cod_fee' => '20', 'handoff_timeout_minutes' => 5])->assertOk();
        $this->putJson("{$this->shop}/policy", ['handoff_timeout_minutes' => null])->assertOk();

        $this->setupPage()->assertJsonPath('policy.refund_policy_text', '7 days')->assertJsonPath('policy.cod_fee', '20.00')
            ->assertJsonPath('policy.handoff_timeout_minutes', null);
    }

    /** @return array<string, array{mixed}> */
    public static function badAmounts(): array
    {
        return [
            'negative' => ['-1'], 'negative number' => [-1], 'three decimals' => ['1.005'], 'above the maximum' => ['1000000.01'],
            'exponent' => ['1e3'], 'floating point number' => [60.5], 'hexadecimal' => ['0x1A'], 'comma' => ['1,000'], 'text' => ['free'],
            'not a number' => ['NAN'], 'true' => [true], 'list' => [['1']], 'very long' => [str_repeat('9', 400)], 'only a dot' => ['.'],
        ];
    }

    #[DataProvider('badAmounts')]
    public function test_a_bad_amount_is_refused_everywhere(mixed $amount): void
    {
        $zone = $this->zone();
        $before = $this->databaseChecksum();

        foreach ([
            'cod_fee' => ['PUT', 'policy', []],
            'free_delivery_threshold' => ['PUT', 'policy', ['free_delivery_enabled' => true]],
            'advance_amount' => ['PUT', 'policy', ['advance_rule' => 'ask']],
            'charge' => ['POST', 'delivery-zones', ['name' => 'New']],
        ] as $field => [$method, $path, $rest]) {
            $this->json($method, "{$this->shop}/{$path}", [$field => $amount] + $rest)->assertUnprocessable()->assertJsonValidationErrorFor($field);
        }
        $this->patchJson("{$this->shop}/delivery-zones/{$zone->id}", ['charge' => $amount])->assertUnprocessable()->assertJsonValidationErrorFor('charge');

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_good_amounts_are_stored_exactly(): void
    {
        foreach (['0' => '0.00', '60' => '60.00', '60.5' => '60.50', '0.07' => '0.07', '1000000' => '1000000.00'] as $sent => $stored) {
            $this->putJson("{$this->shop}/policy", ['cod_fee' => (string) $sent])->assertOk();
            $this->assertSame($stored, DB::table('shop_policies')->value('cod_fee'));
        }
        $this->putJson("{$this->shop}/policy", ['cod_fee' => 25])->assertOk();
        $this->assertSame('25.00', DB::table('shop_policies')->value('cod_fee'));
    }

    public function test_amounts_that_belong_to_a_choice(): void
    {
        $refused = [
            'free_delivery_threshold' => [['free_delivery_enabled' => true], ['free_delivery_enabled' => true, 'free_delivery_threshold' => '0']],
            'advance_amount' => [['advance_rule' => 'ask'], ['advance_rule' => 'required'], ['advance_rule' => 'required', 'advance_amount' => '0.00']],
            'advance_rule' => [['advance_rule' => 'none'], ['advance_rule' => 'sometimes']],
        ];
        foreach ($refused as $field => $bodies) {
            foreach ($bodies as $body) {
                $this->putJson("{$this->shop}/policy", $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);
            }
        }
        $this->putJson("{$this->shop}/policy", ['free_delivery_enabled' => true, 'advance_rule' => 'ask'])->assertJsonValidationErrors([
            'free_delivery_threshold' => 'Enter the order total from which delivery is free.',
            'advance_amount' => 'Enter the advance amount.',
        ]);

        $this->putJson("{$this->shop}/policy", ['free_delivery_enabled' => true, 'free_delivery_threshold' => '500', 'advance_rule' => 'ask', 'advance_amount' => '100'])->assertOk();
        // Turning a choice off drops its amount, also one that is sent along.
        $this->putJson("{$this->shop}/policy", ['free_delivery_enabled' => false, 'free_delivery_threshold' => '500', 'advance_rule' => 'off', 'advance_amount' => '100'])->assertOk();

        $this->assertSame(
            ['free_delivery_enabled' => false, 'free_delivery_threshold' => null, 'advance_rule' => 'off', 'advance_amount' => null],
            array_intersect_key($this->setupPage()->json('policy'), array_flip(['free_delivery_enabled', 'free_delivery_threshold', 'advance_rule', 'advance_amount'])),
        );
    }

    public function test_an_amount_without_its_choice_changes_nothing(): void
    {
        $this->putJson("{$this->shop}/policy", ['free_delivery_threshold' => '500', 'advance_amount' => '100'])->assertOk();

        $this->assertNull($this->setupPage()->json('policy.free_delivery_threshold'));
        $this->assertNull($this->setupPage()->json('policy.advance_amount'));
    }

    public function test_payment_accounts_may_be_none_one_or_several(): void
    {
        $this->assertNull($this->setupPage()->json('policy.payment_accounts'));
        $accounts = [
            ['method' => 'bkash', 'type' => 'send_money', 'number' => '01711000001'],
            ['method' => 'nagad', 'type' => 'payment', 'number' => '+880 1811-000002'],
            ['method' => 'rocket', 'type' => 'cash_out', 'number' => '০১৯১১০০০০০৩'],
        ];

        $this->putJson("{$this->shop}/policy", ['payment_accounts' => $accounts, 'payment_note' => 'বিকাশে নাম লিখবেন।'])->assertOk();

        $stored = $this->setupPage()->assertJsonPath('policy.payment_note', 'বিকাশে নাম লিখবেন।')->json('policy.payment_accounts');
        $this->assertSame(['01711000001', '01811000002', '01911000003'], array_column($stored, 'number'));
        $this->assertSame(['bkash', 'nagad', 'rocket'], array_column($stored, 'method'));
        $this->assertSame(['send_money', 'payment', 'cash_out'], array_column($stored, 'type'));
        $this->assertAudited('policy.updated', 'shop_policy', (int) ShopPolicy::query()->sole()->id, ['payment_accounts', 'payment_note']);

        // Saving the same accounts again is not a change, and other settings leave them alone.
        $this->putJson("{$this->shop}/policy", ['payment_accounts' => $accounts])->assertOk()->assertJsonPath('policy_version', 1);
        $this->putJson("{$this->shop}/policy", ['cod_fee' => '5'])->assertOk();
        $this->assertCount(3, $this->setupPage()->json('policy.payment_accounts'));

        $this->putJson("{$this->shop}/policy", ['payment_accounts' => [], 'payment_note' => ''])->assertOk();
        $this->setupPage()->assertJsonPath('policy.payment_accounts', [])->assertJsonPath('policy.payment_note', null);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badAccounts(): array
    {
        $good = ['method' => 'bkash', 'type' => 'payment', 'number' => '01711000001'];
        $one = static fn (array $change): array => ['payment_accounts' => [$change + $good]];

        return [
            'too short' => [$one(['number' => '0171100000']), 'payment_accounts.0.number'],
            'no such operator' => [$one(['number' => '01211000001']), 'payment_accounts.0.number'],
            'foreign number' => [$one(['number' => '+14155550100']), 'payment_accounts.0.number'],
            'words' => [$one(['number' => 'call me']), 'payment_accounts.0.number'],
            'a number as a number' => [$one(['number' => 1711000001]), 'payment_accounts.0.number'],
            'no number' => [['payment_accounts' => [['method' => 'bkash', 'type' => 'payment']]], 'payment_accounts.0.number'],
            'unknown method' => [$one(['method' => 'bank']), 'payment_accounts.0.method'],
            'unknown type' => [$one(['type' => 'transfer']), 'payment_accounts.0.type'],
            'more keys' => [$one(['name' => 'x']), 'payment_accounts.0'],
            'not a list' => [['payment_accounts' => ['a' => $good]], 'payment_accounts'],
            'too many' => [['payment_accounts' => array_fill(0, 11, $good)], 'payment_accounts'],
            'long note' => [['payment_note' => str_repeat('a', 301)], 'payment_note'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('badAccounts')]
    public function test_a_wrong_payment_account_changes_nothing(array $body, string $field): void
    {
        $before = $this->databaseChecksum();

        $this->putJson("{$this->shop}/policy", $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_staff_cannot_change_payment_accounts(): void
    {
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff', 'shop', [$this->a['shop']->id]);
        $this->signIn($staff->user, $this->a['tenant']->id);

        $this->putJson("{$this->shop}/policy", ['payment_accounts' => [['method' => 'bkash', 'type' => 'payment', 'number' => '01711000001']]])
            ->assertForbidden();

        $this->assertSame(0, ShopPolicy::query()->count());
    }

    public function test_delivery_areas_are_added_changed_switched_off_and_removed(): void
    {
        $id = $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Dhaka', 'charge' => '60'])->assertCreated()
            ->assertExactJson(['id' => DeliveryZone::query()->sole()->id, 'name' => 'Dhaka', 'charge' => '60.00', 'is_active' => true])->json('id');
        $this->assertAudited('delivery_zone.created', 'delivery_zone', $id, ['name', 'charge']);

        $this->patchJson("{$this->shop}/delivery-zones/{$id}", ['name' => 'Dhaka', 'charge' => '70'])->assertOk()->assertJsonPath('charge', '70.00');
        $this->assertAudited('delivery_zone.updated', 'delivery_zone', $id, ['charge']);

        $this->patchJson("{$this->shop}/delivery-zones/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->assertAudited('delivery_zone.updated', 'delivery_zone', $id, ['is_active']);

        $this->deleteJson("{$this->shop}/delivery-zones/{$id}")->assertNoContent();
        $this->assertAudited('delivery_zone.removed', 'delivery_zone', $id, []);
        $this->setupPage()->assertJsonPath('delivery_zones', []);
    }

    public function test_removing_an_area_leaves_its_orders_alone(): void
    {
        $zone = $this->zone();
        $this->a['order']->update(['delivery_zone_name' => $zone->name, 'delivery_charge' => '60.00']);
        $order = $this->a['order']->fresh()->toArray();

        $this->deleteJson("{$this->shop}/delivery-zones/{$zone->id}")->assertNoContent();

        $this->assertSame($order, $this->a['order']->fresh()->toArray());
    }

    public function test_two_areas_cannot_have_the_same_name(): void
    {
        $this->zone();
        $other = $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Sylhet', 'charge' => '120'])->assertCreated()->json('id');

        $this->postJson("{$this->shop}/delivery-zones", ['name' => 'dhaka', 'charge' => '1'])->assertUnprocessable()->assertJsonValidationErrorFor('name');
        $this->patchJson("{$this->shop}/delivery-zones/{$other}", ['name' => 'Dhaka'])->assertUnprocessable()->assertJsonValidationErrorFor('name');

        // Another shop of the same business may use it.
        $second = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $this->postJson("/merchant/shops/{$second->id}/delivery-zones", ['name' => 'Dhaka', 'charge' => '1'])->assertCreated();
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function everyChange(): array
    {
        return [
            'shop created' => ['POST', '/merchant/shops', ['name' => 'Another']],
            'shop details' => ['PATCH', '{shop}', ['name' => 'Changed']],
            'policy' => ['PUT', '{shop}/policy', ['cod_fee' => '5']],
            'area created' => ['POST', '{shop}/delivery-zones', ['name' => 'Khulna', 'charge' => '5']],
            'area changed' => ['PATCH', '{shop}/delivery-zones/{zone}', ['charge' => '5']],
            'area removed' => ['DELETE', '{shop}/delivery-zones/{zone}', []],
            'channel created' => ['POST', '{shop}/channels', ['type' => 'whatsapp', 'name' => 'W', 'external_identifier' => '5551234567']],
            'channel changed' => ['PATCH', '{shop}/channels/{channel}', ['access_token' => 'fake-page-token-000001']],
            'AI key saved' => ['PUT', '{shop}/secrets', ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000001']],
            'AI key removed' => ['PUT', '{shop}/secrets', ['provider' => 'gemini', 'remove_api_key' => true]],
            'product source created' => ['POST', '{shop}/product-sources', ['name' => 'List', 'authority_mode' => 'internal']],
            'product source changed' => ['PUT', '{shop}/product-sources/{source}', ['name' => 'Changed']],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('everyChange')]
    public function test_without_its_audit_row_no_change_is_saved(string $method, string $uri, array $body): void
    {
        $zone = $this->zone();
        $this->putJson("{$this->shop}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000000'])->assertOk();
        $uri = strtr($uri, ['{shop}' => $this->shop, '{zone}' => $zone->id, '{channel}' => $this->a['channel']->id, '{source}' => $this->a['source']->id]);
        $before = $this->databaseChecksum();
        $isDown = true;
        AuditLog::creating(function () use (&$isDown): void {
            if ($isDown) {
                throw new RuntimeException('Audit is down.');
            }
        });

        $this->json($method, $uri, $body)->assertServerError();
        $this->assertSame($before, $this->databaseChecksum());

        // The same request works once the audit does, so the refusal above was about the audit.
        $isDown = false;
        $rows = AuditLog::query()->count();
        $this->assertTrue($this->json($method, $uri, $body)->isSuccessful());
        $this->assertSame($rows + 1, AuditLog::query()->count());
        $this->assertNotSame($before, $this->databaseChecksum());
    }

    private function zone(): DeliveryZone
    {
        return DeliveryZone::query()->create(['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'name' => 'Dhaka', 'charge' => '60.00']);
    }
}
