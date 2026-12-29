<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\CatalogImport;
use App\Domain\Catalog\Models\Product;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

class CsvImportTest extends CsvImportTestCase
{
    private const FILE = "Code,Name,Price,Description,Availability\nPJ-1,Panjabi,850,Cotton,in stock\nSH-2,Shirt,500,,out of stock\n";

    public function test_the_columns_are_guessed_and_the_changes_are_shown_before_anything_is_saved(): void
    {
        $this->postJson("{$this->shop}/products", ['name' => 'Shirt', 'price' => '450', 'sku' => 'sh-2', 'availability' => 'out_of_stock'])->assertCreated();
        $this->postJson("{$this->shop}/products", ['name' => 'Cap', 'price' => '100', 'sku' => 'CP-3'])->assertCreated();
        $upload = $this->upload(self::FILE."CP-3,Cap,100,,\n")->assertCreated()
            ->assertJsonPath('headers', ['Code', 'Name', 'Price', 'Description', 'Availability'])
            ->assertJsonPath('columns', ['sku' => 0, 'name' => 1, 'price' => 2, 'description' => 3, 'availability' => 4, 'is_active' => null])
            ->assertJsonPath('rows', 3);
        $url = "{$this->shop}/imports/{$upload->json('id')}";
        $before = $this->databaseChecksum();

        $preview = $this->putJson("{$url}/columns", ['columns' => $upload->json('columns')])->assertOk()->json();

        $this->assertSame(['PJ-1'], array_column($preview['new'], 'sku'));
        $this->assertEquals(['price' => '850.00', 'description' => 'Cotton', 'availability' => 'in_stock', 'name' => 'Panjabi'], array_intersect_key($preview['new'][0]['values'], array_flip(['price', 'description', 'availability', 'name'])));
        $this->assertSame([['line' => 3, 'changes' => ['price' => ['from' => '450.00', 'to' => '500.00']]]], array_map(
            static fn (array $row): array => ['line' => $row['line'], 'changes' => $row['changes']],
            $preview['changed'],
        ));
        $this->assertSame([1, []], [$preview['unchanged'], $preview['bad']]);
        $this->assertSame(1, Product::query()->whereNotNull('sku')->where('sku', 'sh-2')->where('price', '450.00')->count());
        $this->assertNotSame($before, $this->databaseChecksum()); // only the upload itself
        $this->assertSame(2, Product::query()->whereNotNull('sku')->count());

        $this->postJson("{$url}/save", ['revision' => $preview['revision']])->assertOk()
            ->assertJson(['created' => 1, 'updated' => 1, 'unchanged' => 1, 'conflicts' => [], 'bad' => []]);

        $products = $this->products();
        $this->assertSame(['500.00', 'out_of_stock'], [$products['sh-2']['price'], $products['sh-2']['availability']]);
        $this->assertSame(['850.00', 'Cotton', 'in_stock'], [$products['PJ-1']['price'], $products['PJ-1']['description'], $products['PJ-1']['availability']]);
        $this->getJson("{$this->shop}/catalog/{$products['PJ-1']['id']}")->assertOk()->assertJsonPath('price', '850.00');
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'product.updated')->where('subject_id', $products['sh-2']['id'])->where('metadata->via', 'csv')->count());
    }

    public function test_the_merchant_can_correct_the_columns(): void
    {
        $import = $this->preview("Item no,Title,MRP\nA-1,Saree,1200\n", ['sku' => 0, 'name' => 1, 'price' => 2, 'description' => null, 'availability' => null, 'is_active' => null]);
        $this->assertEquals(['name' => 'Saree', 'price' => '1200.00', 'availability' => 'in_stock', 'is_active' => true], $import['preview']['new'][0]['values']);
        $this->save($import)->assertOk()->assertJsonPath('created', 1);

        $this->assertSame('1200.00', $this->products()['A-1']['price']);
    }

    public function test_a_wrong_choice_of_columns_is_refused(): void
    {
        $url = "{$this->shop}/imports/{$this->upload("code,name,price\nA,B,1\n")->json('id')}/columns";

        $this->putJson($url, ['columns' => ['name' => 1, 'price' => 2]])->assertStatus(422)->assertJsonValidationErrors('columns.sku');
        $this->putJson($url, ['columns' => ['sku' => 0, 'name' => 3]])->assertStatus(422);
        $this->putJson($url, ['columns' => ['sku' => 0, 'name' => 0]])->assertStatus(422);
    }

    /** A second upload of the same file with new prices updates by code. */
    public function test_the_same_file_with_new_prices_updates_and_makes_no_duplicates(): void
    {
        $this->assertSame(2, $this->import(self::FILE)['created']);
        $count = Product::query()->count();

        $again = $this->import(str_replace(['850', '500'], ['900', '550'], self::FILE));

        $this->assertSame([0, 2, 0], [$again['created'], $again['updated'], $again['unchanged']]);
        $this->assertSame($count, Product::query()->count());
        $this->assertSame(['900.00', '550.00'], [$this->products()['PJ-1']['price'], $this->products()['SH-2']['price']]);
    }

    public function test_a_file_with_only_codes_and_prices_changes_only_the_prices(): void
    {
        $this->import(self::FILE);

        $result = $this->import("code,price\nPJ-1,875\nNEW-1,10\n");

        $this->assertSame([0, 1], [$result['created'], $result['updated']]);
        $this->assertSame([['line' => 3, 'reason' => 'A new product needs a name and a price.']], array_map(
            static fn (array $row): array => ['line' => $row['line'], 'reason' => $row['reason']],
            $result['bad'],
        ));
        $product = $this->products()['PJ-1'];
        $this->assertSame(['Panjabi', 'Cotton', '875.00', true], [$product['name'], $product['description'], $product['price'], $product['is_active']]);
    }

    public function test_two_thousand_rows_are_saved_with_few_queries_and_well_within_a_request(): void
    {
        $rows = static fn (int $price): string => "code,name,price,description,availability\n"
            .implode('', array_map(static fn (int $n): string => "C{$n},Product {$n},{$price},Some words about it,".($n % 2 ? 'in stock' : 'low stock')."\n", range(1, 2000)));

        foreach ([[10, 'created'], [20, 'updated']] as [$price, $what]) {
            $import = $this->preview($rows($price));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);
            $this->save($import)->assertOk()->assertJsonPath($what, 2000);
            $seconds = (hrtime(true) - $start) / 1e9;
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            fwrite(STDERR, sprintf("\n[2000 rows %s: %.2f s, %d queries, %s]\n", $what, $seconds, $queries, DB::selectOne('SELECT VERSION() v')->v));

            $this->assertLessThan(60, $queries);
            $this->assertLessThan(10, $seconds);
        }
    }

    public function test_a_product_changed_after_the_preview_is_shown_and_not_overwritten(): void
    {
        $this->import(self::FILE);
        $import = $this->preview(str_replace(['850', '500'], ['900', '550'], self::FILE)."NEW-1,New,5,,\n");
        $id = $this->products()['PJ-1']['id'];
        $this->patchJson("{$this->shop}/products/{$id}", ['price' => '999'])->assertOk();
        $this->postJson("{$this->shop}/products", ['name' => 'Taken', 'price' => '1', 'sku' => 'new-1'])->assertCreated();

        $result = $this->save($import)->assertOk()->json();

        $this->assertSame([0, 1, 0], [$result['created'], $result['updated'], $result['unchanged']]);
        $this->assertSame([2, 4], array_column($result['conflicts'], 'line'));
        $this->assertSame(['from' => '999.00', 'to' => '900.00'], $result['conflicts'][0]['changes']['price']);
        $this->assertSame(['999.00', '550.00', '1.00'], [$this->products()['PJ-1']['price'], $this->products()['SH-2']['price'], $this->products()['new-1']['price']]);
    }

    public function test_a_change_of_availability_alone_is_also_a_conflict(): void
    {
        $this->import(self::FILE);
        $import = $this->preview("code,price\nPJ-1,900\n");
        $this->patchJson("{$this->shop}/products/{$this->products()['PJ-1']['id']}/availability", ['availability_status' => 'out_of_stock'])->assertOk();

        $this->assertSame([2], array_column($this->save($import)->assertOk()->json('conflicts'), 'line'));
        $this->assertSame('850.00', $this->products()['PJ-1']['price']);
    }

    public function test_a_product_that_lost_its_code_after_the_preview_is_not_made_again(): void
    {
        $this->import(self::FILE);
        $import = $this->preview(str_replace('850', '900', self::FILE));
        $this->patchJson("{$this->shop}/products/{$this->products()['PJ-1']['id']}", ['sku' => 'PJ-9'])->assertOk();
        $count = Product::query()->count();

        $this->assertSame([2], array_column($this->save($import)->assertOk()->json('conflicts'), 'line'));
        $this->assertSame($count, Product::query()->count());
    }

    public function test_saving_an_upload_twice_changes_nothing_the_second_time(): void
    {
        $import = $this->preview(self::FILE);
        $first = $this->save($import)->assertOk()->json();
        $this->patchJson("{$this->shop}/products/{$this->products()['PJ-1']['id']}", ['price' => '1'])->assertOk();
        $before = $this->databaseChecksum();

        $this->assertSame($first, $this->save($import)->assertOk()->json());

        $this->assertSame($before, $this->databaseChecksum());
        $this->putJson("{$import['url']}/columns", ['columns' => ['sku' => 0]])->assertStatus(422);
    }

    public function test_only_the_preview_the_merchant_saw_can_be_saved(): void
    {
        $upload = $this->upload(self::FILE)->assertCreated();
        $url = "{$this->shop}/imports/{$upload->json('id')}";
        $this->postJson("{$url}/save", ['revision' => 'none'])->assertStatus(422);
        $first = $this->putJson("{$url}/columns", ['columns' => $upload->json('columns')])->json('revision');
        $this->putJson("{$url}/columns", ['columns' => ['description' => null] + $upload->json('columns')])->assertOk();
        $before = $this->databaseChecksum();

        $this->postJson("{$url}/save", ['revision' => $first])->assertStatus(422);

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_an_upload_belongs_to_its_shop_and_person(): void
    {
        $import = $this->preview(self::FILE);
        $columns = ['columns' => ['sku' => 0]];
        $id = basename($import['url']);
        $second = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $b = $this->seedTenantFixture('other');
        $before = $this->databaseChecksum();

        $elsewhere = "/merchant/shops/{$second->id}/imports/{$id}";
        $this->putJson("{$elsewhere}/columns", $columns)->assertNotFound();
        $this->postJson("{$elsewhere}/save", ['revision' => $import['preview']['revision']])->assertNotFound();
        $this->signIn($admin, $this->a['tenant']->id);
        $this->putJson("{$import['url']}/columns", $columns)->assertNotFound();
        $this->save($import)->assertNotFound();
        $this->signIn($staff, $this->a['tenant']->id);
        $this->upload(self::FILE)->assertForbidden();
        $this->save($import)->assertForbidden();
        $this->signIn($b['user'], $b['tenant']->id);
        $this->save($import)->assertNotFound();
        $this->putJson("/merchant/shops/{$b['shop']->id}/imports/{$id}/columns", $columns)->assertNotFound();

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_a_code_of_the_connected_system_is_a_bad_row(): void
    {
        $this->a['product']->update(['sku' => 'EXT-1']);

        $result = $this->import("code,name,price\nEXT-1,Mine,1\n");

        $this->assertSame([0, [2]], [$result['updated'], array_column($result['bad'], 'line')]);
        $this->assertSame('850.00', $this->a['product']->fresh()->price);
    }

    public function test_uploads_are_erased_by_the_scheduler_after_a_day(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $old = $this->preview(self::FILE);
        $this->travel(2)->hours();
        $young = $this->preview(self::FILE);
        $this->travel(22)->hours();
        $this->travel(1)->minutes();

        Artisan::call('catalog:erase-imports');

        $this->assertSame([(int) basename($young['url'])], CatalogImport::query()->pluck('id')->all());
        $this->save($old)->assertNotFound();
        $events = collect(Schedule::events())->filter(static fn ($event): bool => str_contains((string) $event->command, 'catalog:erase-imports'));
        $this->assertSame(['0 * * * *'], $events->pluck('expression')->values()->all());
    }
}
