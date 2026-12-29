<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Catalog\ProductSearch;
use App\Domain\Tenancy\Models\Shop;
use PHPUnit\Framework\Attributes\DataProvider;

/** The search the AI will use (no route yet) and the search box of the product list. */
class ProductSearchTest extends ShopSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->add('Red Panjabi', 'PJ-10', 'Cotton for Eid');
        $this->add('Blue Shirt', 'SH-10', 'Office wear, goes with a red tie');
        $this->add('লাল শাড়ি', 'SR-১২', 'সুতি, ঈদের জন্য');
        $this->add('Silk 100% saree', 'SR_1', 'Pure');
        $this->add('Silk 1000 saree', 'SRX1', 'Pure');
        $this->add('Old Panjabi', 'PJ-0', 'Cotton', active: false);
    }

    private function add(string $name, ?string $sku, ?string $description = null, bool $active = true): void
    {
        $this->postJson("{$this->shop}/products", compact('name', 'sku', 'description') + ['price' => '10', 'is_active' => $active])->assertCreated();
    }

    /** @return list<string> Names, best first, as the AI gets them. */
    private function assistant(string $words, ?int &$total = null): array
    {
        $found = app(ProductSearch::class)->forAssistant($this->a['tenant']->id, $this->a['shop']->id, $words);
        $total = $found['total'];

        return $found['products']->pluck('name')->all();
    }

    /** @return array<string, array{string, list<string>}> */
    public static function searches(): array
    {
        return [
            'name before description' => ['red', ['Red Panjabi', 'Blue Shirt']],
            'several spellings at once' => ['panjabi পাঞ্জাবি punjabi', ['Red Panjabi']],
            'both words before one' => ['red shirt', ['Blue Shirt', 'Red Panjabi']],
            'upper case' => ['PANJABI', ['Red Panjabi']],
            'code' => ['sh-10', ['Blue Shirt']],
            'Bangla name' => ['শাড়ি', ['লাল শাড়ি']],
            'Bangla written with one code point for ড়' => ["শা\u{09DC}ি", ['লাল শাড়ি']],
            'Bangla description' => ['সুতি', ['লাল শাড়ি']],
            'a joiner nobody sees' => ["শা\u{200C}ড়ি", ['লাল শাড়ি']],
            'Latin digits for Bangla ones' => ['SR-12', ['লাল শাড়ি']],
            'percent is text' => ['100%', ['Silk 100% saree']],
            'underscore is text' => ['SR_1', ['Silk 100% saree']],
            'percent alone' => ['%', ['Silk 100% saree']],
            'escape sign' => ['!', []],
            'backslash' => ['\\', []],
            'nothing' => ['   ', []],
            'unknown' => ['jacket', []],
        ];
    }

    /** @param  list<string>  $names */
    #[DataProvider('searches')]
    public function test_the_assistant_finds_active_products_best_first(string $words, array $names): void
    {
        $this->assertSame($names, $this->assistant($words, $total));
        $this->assertSame(count($names), $total);
    }

    public function test_at_most_ten_come_back_with_the_number_of_all(): void
    {
        foreach (range(1, 12) as $n) {
            $this->add("Cap {$n}", null);
        }
        $this->add('Best', 'CAP');

        $names = $this->assistant('cap', $total);

        $this->assertSame([10, 13, 'Best'], [count($names), $total, $names[0]]);
    }

    public function test_only_this_shop_is_searched(): void
    {
        $second = Shop::query()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Second', 'slug' => 'second']);
        $this->postJson("/merchant/shops/{$second->id}/products", ['name' => 'Red Hat', 'price' => '1'])->assertCreated();
        $b = $this->seedTenantFixture('other');

        $this->assertNotContains('Red Hat', $this->assistant('red'));
        $this->assertSame([], $this->assistant('other'));
        $this->assertSame([], app(ProductSearch::class)->forAssistant($b['tenant']->id, $this->a['shop']->id, 'red')['products']->all());
        $this->getJson("{$this->shop}/products?q=hat")->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_the_merchants_list_also_shows_inactive_products_and_has_pages(): void
    {
        $this->getJson("{$this->shop}/products?q=panjabi")->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.1.name', 'Old Panjabi');
        foreach (range(1, 50) as $n) {
            $this->add("Cap {$n}", null);
        }

        $this->getJson("{$this->shop}/products")->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('meta.total', 57)->assertJsonPath('meta.last_page', 2);
        $this->getJson("{$this->shop}/products?page=2")->assertOk()->assertJsonCount(7, 'data');
    }
}
