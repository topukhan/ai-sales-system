<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use App\Models\User;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/** Two changes to one shop's catalog at the same moment, each in its own process and database connection. */
class SameMomentCatalogTest extends CsvImportTestCase
{
    use HoldsLocks;

    private const CODES = ['A-1', 'B-1', 'C-1'];

    public function test_two_imports_of_the_same_new_codes_make_no_duplicates(): void
    {
        [$admin, $first, $second] = $this->twoImports(10, 20);

        $answers = $this->together([$this->saving($this->a['user'], $first), $this->saving($admin, $second)]);

        $this->assertSame([200, 200], array_column($answers, 'status'), json_encode($answers));
        $results = array_map(static fn (array $answer): array => json_decode($answer['body'], true), $answers);
        $this->assertEqualsCanonicalizing([3, 0], array_column($results, 'created'));
        $this->assertEqualsCanonicalizing([0, 3], array_map(static fn (array $r): int => count($r['conflicts']), $results));
        $this->assertOneProductPerCodeWithOnePrice();
    }

    public function test_two_imports_that_update_the_same_codes_leave_no_row_half_applied(): void
    {
        $this->import($this->file(1));
        [$admin, $first, $second] = $this->twoImports(10, 20);

        // A product row is held, not the shop: without the shop's lock both would read the old prices and then write.
        $answers = $this->whileHolding('products', ['id' => (int) Product::query()->where('sku', 'A-1')->value('id')], [
            $this->saving($this->a['user'], $first), $this->saving($admin, $second),
        ]);

        $this->assertSame([200, 200], array_column($answers, 'status'), json_encode($answers));
        $results = array_map(static fn (array $answer): array => json_decode($answer['body'], true), $answers);
        $this->assertEqualsCanonicalizing([3, 0], array_column($results, 'updated'));
        $this->assertEqualsCanonicalizing([0, 3], array_map(static fn (array $r): int => count($r['conflicts']), $results));
        $this->assertOneProductPerCodeWithOnePrice();
    }

    public function test_one_upload_saved_twice_at_once_is_applied_once(): void
    {
        $import = $this->preview($this->file(10));

        $answers = $this->together([$this->saving($this->a['user'], $import), $this->saving($this->a['user'], $import)]);

        $this->assertSame([200, 200], array_column($answers, 'status'), json_encode($answers));
        $this->assertSame($answers[0]['body'], $answers[1]['body']);
        $this->assertSame(3, AuditLog::query()->where('event', 'product.created')->count());
        $this->assertOneProductPerCodeWithOnePrice();
    }

    public function test_the_same_code_typed_twice_at_once_is_saved_once(): void
    {
        $add = fn () => $this->send($this->a['user'], 'POST', "{$this->shop}/products", ['name' => 'Panjabi', 'price' => '1', 'sku' => 'A-1']);

        $answers = $this->together([$add, $add]);

        $this->assertEqualsCanonicalizing([201, 422], array_column($answers, 'status'), json_encode($answers));
        $this->assertStringContainsString('already has this code', implode('', array_column($answers, 'body')));
        $this->assertSame(1, Product::query()->where('sku', 'A-1')->count());
    }

    public function test_an_edit_during_a_save_is_not_lost(): void
    {
        $this->import($this->file(1));
        $import = $this->preview($this->file(10));
        $id = $this->products()['A-1']['id'];

        $answers = $this->together([
            fn () => $this->send($this->a['user'], 'PATCH', "{$this->shop}/products/{$id}", ['price' => '7']),
            $this->saving($this->a['user'], $import),
        ]);

        $this->assertSame([200, 200], array_column($answers, 'status'), json_encode($answers));
        $this->assertSame([2], array_column(json_decode($answers[1]['body'], true)['conflicts'], 'line'));
        $this->assertSame('7.00', Product::query()->findOrFail($id)->price);
    }

    private function file(int $price): string
    {
        return "code,name,price\n".implode('', array_map(static fn (string $code): string => "{$code},Item,{$price}\n", self::CODES));
    }

    /** @return array{User, array<string, mixed>, array<string, mixed>} Two people with a preview each. */
    private function twoImports(int $first, int $second): array
    {
        $mine = $this->preview($this->file($first));
        $admin = $this->member($this->a['tenant']->id, 'admin', 'admin')->user;
        $this->signIn($admin, $this->a['tenant']->id);
        $theirs = $this->preview($this->file($second));

        return [$admin, $mine, $theirs];
    }

    /** @param  array<string, mixed>  $import */
    private function saving(User $user, array $import): \Closure
    {
        return fn () => $this->send($user, 'POST', "{$import['url']}/save", ['revision' => $import['preview']['revision']]);
    }

    /** @param  array<string, mixed>  $data */
    private function send(User $user, string $method, string $uri, array $data): RequestProcess
    {
        return new RequestProcess($user, [['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]], [$method, $uri, $data]]);
    }

    /**
     * @param  list<\Closure(): RequestProcess>  $starts
     * @return array<array-key, array{status: int, body: string}>
     */
    private function together(array $starts): array
    {
        return $this->whileHolding('shops', ['id' => $this->a['shop']->id], $starts);
    }

    private function assertOneProductPerCodeWithOnePrice(): void
    {
        $products = Product::query()->whereIn('sku', self::CODES)->get();
        $this->assertCount(3, $products);
        $this->assertCount(1, $products->pluck('price')->unique(), 'One file won for every row.');
        $this->assertSame(3, AvailabilityRecord::query()->whereIn('product_id', $products->pluck('id'))->count());
    }
}
