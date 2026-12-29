<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Tenancy\Models\Shop;
use PHPUnit\Framework\Attributes\DataProvider;

/** A product made or changed by the form or the API. */
class ProductTest extends ShopSetupTestCase
{
    /** @param  array<string, mixed>  $data */
    private function createProduct(array $data = []): int
    {
        return (int) $this->postJson("{$this->shop}/products", $data + ['name' => 'Panjabi', 'price' => '850'])->assertCreated()->json('id');
    }

    public function test_a_new_product_can_be_read_and_ordered_at_once(): void
    {
        $id = $this->createProduct(['sku' => '  PJ-1 ', 'description' => 'Cotton', 'availability' => 'low_stock']);

        $this->assertAudited('product.created', 'product', $id, ['name', 'code', 'description', 'price', 'active', 'availability']);
        $this->getJson("{$this->shop}/catalog/{$id}")->assertOk()
            ->assertJsonPath('name', 'Panjabi')->assertJsonPath('price', '850.00')->assertJsonPath('availability_status', 'low_stock');
        $this->postJson("{$this->shop}/orders", [
            'conversation_id' => $this->a['conversation']->id, 'idempotency_key' => 'k1', 'customer_name' => 'Buyer', 'phone' => '01711000009',
            'delivery_address' => 'Dhaka', 'payment_method' => 'cod', 'items' => [['product_id' => $id, 'quantity' => 2]],
        ])->assertCreated()->assertJsonPath('subtotal', '1700.00');

        $product = Product::query()->findOrFail($id);
        $this->assertSame(['PJ-1', 'Cotton'], [$product->sku, $product->description]);
    }

    public function test_without_a_choice_a_product_is_active_and_in_stock(): void
    {
        $this->postJson("{$this->shop}/products", ['name' => 'Panjabi', 'price' => 850])->assertCreated()
            ->assertJsonPath('sku', null)->assertJsonPath('is_active', true)->assertJsonPath('availability', 'in_stock')
            ->assertJsonPath('price', '850.00')->assertJsonPath('editable', true);
        $this->createProduct(['sku' => '   ']);
        $this->createProduct(['sku' => null]);

        $this->assertSame(3, AvailabilityRecord::query()->whereIn('product_id', Product::query()->whereNull('sku')->where('name', 'Panjabi')->pluck('id'))->count());
    }

    public function test_a_change_is_saved_with_its_availability_and_only_real_changes_are_audited(): void
    {
        $id = $this->createProduct(['sku' => 'PJ-1', 'description' => 'Cotton']);
        $url = "{$this->shop}/products/{$id}";

        $this->patchJson($url, ['price' => '900.50', 'availability' => 'out_of_stock', 'is_active' => false])->assertOk()
            ->assertJsonPath('price', '900.50')->assertJsonPath('availability', 'out_of_stock')->assertJsonPath('sku', 'PJ-1')
            ->assertJsonPath('description', 'Cotton')->assertJsonPath('is_active', false);
        $this->assertAudited('product.updated', 'product', $id, ['price', 'availability', 'active']);
        $this->assertSame('out_of_stock', AvailabilityRecord::query()->where('product_id', $id)->sole()->status);

        $rows = AuditLog::query()->count();
        $this->patchJson($url, ['price' => '900.5', 'name' => 'Panjabi', 'sku' => 'PJ-1', 'availability' => 'out_of_stock'])->assertOk();
        $this->assertSame($rows, AuditLog::query()->count());

        $this->patchJson($url, ['sku' => '', 'description' => ''])->assertOk()->assertJsonPath('sku', null)->assertJsonPath('description', null);
    }

    public function test_editing_a_product_that_had_no_availability_record_gives_it_one(): void
    {
        $product = Product::query()->create(['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'name' => 'Old', 'price' => '10.00']);
        $this->getJson("{$this->shop}/catalog/{$product->id}")->assertNotFound();

        $this->patchJson("{$this->shop}/products/{$product->id}", ['name' => 'Old'])->assertOk();

        $this->getJson("{$this->shop}/catalog/{$product->id}")->assertOk();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedInput(): array
    {
        return [
            'a price with a fraction as a JSON number' => [['price' => 850.55], 'price'],
            'a negative price' => [['price' => '-1'], 'price'],
            'three decimals' => [['price' => '1.005'], 'price'],
            'no name' => [['name' => ' '], 'name'],
            'a long code' => [['sku' => str_repeat('x', 129)], 'sku'],
            'an unknown availability' => [['availability' => 'soon'], 'availability'],
            'a very long description' => [['description' => str_repeat('x', 5001)], 'description'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('refusedInput')]
    public function test_wrong_input_is_refused_and_nothing_is_saved(array $data, string $field): void
    {
        $id = $this->createProduct();
        $before = $this->databaseChecksum();

        $this->postJson("{$this->shop}/products", $data + ['name' => 'New', 'price' => '1'])->assertStatus(422)->assertJsonValidationErrors($field);
        $this->patchJson("{$this->shop}/products/{$id}", $data)->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_a_code_is_used_once_in_a_shop(): void
    {
        $this->createProduct(['sku' => 'PJ-1']);
        $other = $this->createProduct(['sku' => 'PJ-2']);
        $before = $this->databaseChecksum();

        foreach ([['PJ-1'], [' pj-1 '], ["\u{00A0}PJ-1\u{00A0}"]] as [$code]) {
            $this->postJson("{$this->shop}/products", ['name' => 'Copy', 'price' => '1', 'sku' => $code])
                ->assertStatus(422)->assertJsonPath('errors.sku.0', 'Another product of this shop already has this code.');
        }
        $this->patchJson("{$this->shop}/products/{$other}", ['sku' => 'pj-1'])->assertStatus(422)->assertJsonValidationErrors('sku');
        $this->assertSame($before, $this->databaseChecksum());

        $second = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $this->postJson("/merchant/shops/{$second->id}/products", ['name' => 'Panjabi', 'price' => '850', 'sku' => 'PJ-1'])->assertCreated();
    }

    public function test_a_product_of_an_external_source_is_not_edited_here(): void
    {
        $id = $this->a['product']->id;
        $before = $this->databaseChecksum();

        $this->patchJson("{$this->shop}/products/{$id}", ['name' => 'Mine now'])->assertStatus(422);
        $this->patchJson("{$this->shop}/products/{$id}/availability", ['availability_status' => 'in_stock', 'price' => '1'])->assertStatus(422);

        $this->assertSame($before, $this->databaseChecksum());
        $this->getJson("{$this->shop}/products")->assertJsonPath('data.0.editable', false);
    }

    public function test_the_connected_system_cannot_bring_in_a_code_that_is_taken(): void
    {
        $this->createProduct(['sku' => 'PJ-1']);
        $source = "{$this->shop}/product-sources/{$this->a['source']->id}/sync";
        $before = Product::query()->count();

        $this->postJson($source, ['external_product_id' => 'e1', 'name' => 'Theirs', 'sku' => 'pj-1', 'price' => '10.00', 'availability_status' => 'in_stock'])
            ->assertStatus(409);

        $this->assertSame($before, Product::query()->count());
    }

    public function test_staff_read_the_list_but_change_nothing_and_strangers_see_nothing(): void
    {
        $id = $this->createProduct();
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $b = $this->seedTenantFixture('other');
        $before = $this->databaseChecksum();

        $this->signIn($staff, $this->a['tenant']->id);
        $this->getJson("{$this->shop}/products")->assertOk();
        $this->get("{$this->shop}/catalog")->assertOk()->assertViewHas('props.canManage', false);
        $this->postJson("{$this->shop}/products", ['name' => 'X', 'price' => '1'])->assertForbidden();
        $this->patchJson("{$this->shop}/products/{$id}", ['name' => 'X'])->assertForbidden();

        $this->signIn($b['user'], $b['tenant']->id);
        $this->getJson("{$this->shop}/products")->assertNotFound();
        $this->patchJson("/merchant/shops/{$b['shop']->id}/products/{$id}", ['name' => 'X'])->assertNotFound();

        $this->assertSame($before, $this->databaseChecksum());
    }
}
