<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\SearchText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds products of one shop by any of several words, in name, code and description. The words come from outside,
 * so `%` and `_` in them are plain text.
 */
final class ProductSearch
{
    private const ASSISTANT_LIMIT = 10;

    private const PAGE = 50;

    private const MAXIMUM_WORDS = 10;

    /**
     * For the AI: active products only, the best match first, and the number of all matches. No words, no products.
     *
     * @return array{products: Collection<int, Product>, total: int}
     */
    public function forAssistant(int $tenantId, int $shopId, string $words): array
    {
        $terms = self::terms($words);
        if ($terms === []) {
            return ['products' => new Collection, 'total' => 0];
        }
        $query = $this->matching($tenantId, $shopId, $terms)->where('is_active', true);
        $total = (clone $query)->count();

        return ['products' => $this->bestFirst($query, $terms)->limit(self::ASSISTANT_LIMIT)->get(), 'total' => $total];
    }

    /**
     * For the merchant's list: every product, in pages.
     *
     * @return array{products: Collection<int, Product>, total: int, page: int, last_page: int}
     */
    public function forMerchant(int $tenantId, int $shopId, string $words, int $page): array
    {
        $terms = self::terms($words);
        $query = $this->matching($tenantId, $shopId, $terms);
        $total = (clone $query)->count();
        $terms === [] ? $query->orderByDesc('id') : $this->bestFirst($query->orderByDesc('is_active'), $terms);

        return [
            'products' => $query->with('availability')->forPage($page, self::PAGE)->get(),
            'total' => $total, 'page' => $page, 'last_page' => max(1, (int) ceil($total / self::PAGE)),
        ];
    }

    /** @return list<string> */
    private static function terms(string $words): array
    {
        $terms = preg_split('/[ ,]+/', SearchText::of(mb_substr($words, 0, 200)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($terms)), 0, self::MAXIMUM_WORDS);
    }

    /**
     * @param  list<string>  $terms
     * @return Builder<Product>
     */
    private function matching(int $tenantId, int $shopId, array $terms): Builder
    {
        return Product::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->when($terms !== [], static fn (Builder $query) => $query->where(static function (Builder $any) use ($terms): void {
                foreach ($terms as $term) {
                    foreach (['search_name', 'search_code', 'search_description'] as $column) {
                        $any->orWhereRaw("{$column} LIKE ? ESCAPE '!'", ['%'.self::literal($term).'%']);
                    }
                }
            }));
    }

    /**
     * The whole code counts most, then a whole word of the name, a part of it, a part of the code, and the description.
     *
     * @param  Builder<Product>  $query
     * @param  list<string>  $terms
     * @return Builder<Product>
     */
    private function bestFirst(Builder $query, array $terms): Builder
    {
        $score = "CASE WHEN search_code = ? THEN 100 WHEN CONCAT(' ', search_name, ' ') LIKE ? ESCAPE '!' THEN 30 "
            ."WHEN search_name LIKE ? ESCAPE '!' THEN 20 WHEN search_code LIKE ? ESCAPE '!' THEN 15 "
            ."WHEN search_description LIKE ? ESCAPE '!' THEN 5 ELSE 0 END";
        $values = [];
        foreach ($terms as $term) {
            $part = '%'.self::literal($term).'%';
            array_push($values, $term, '% '.self::literal($term).' %', $part, $part, $part);
        }

        return $query->orderByRaw(implode(' + ', array_fill(0, count($terms), "({$score})")).' DESC', $values)->orderBy('search_name')->orderBy('id');
    }

    private static function literal(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }
}
