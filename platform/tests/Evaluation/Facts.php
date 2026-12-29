<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Domain\Ai\Words\TextForm;

/**
 * A fact that an answer must state: price:<product>, charge:<area>, cod_fee, free_from, refund, available:<product>,
 * unavailable:<product>. It is compared with what the text says: a denied or contradicted value does not count.
 */
final class Facts
{
    private const HAVE = '(?<![a-z])(?:available|in stock|have|has|ache|achhe|ase)(?![a-z])|আছে|পাওয়া যাবে|স্টকে';

    private const YES = '(?<![a-z])(?:yes|ji)(?![a-z])|(?<![\p{L}\p{M}])(?:জি|হ্যাঁ)(?![\p{L}\p{M}])';

    private const GONE = '(?<![a-z])(?:unavailable|sold out|out of stock|stock out|nei|nai|ses|shesh)(?![a-z])|স্টক আউট|(?<![\p{L}\p{M}])(?:নেই|নাই|শেষ)(?![\p{L}\p{M}])';

    /** A clause that says nothing sure about this product. */
    private const OPEN = '(?<![a-z])(?:if|whether|kina|will check|other|another|onno)(?![a-z])|কিনা|কি না|অন্য';

    /** A fact as the reader of the results gets it. */
    public static function told(string $reference): string
    {
        $shop = Cases::shop();
        [$kind, $of] = explode(':', $reference, 2) + [1 => ''];

        return match ($kind) {
            'price' => "{$shop['products'][$of][0]}: price {$shop['products'][$of][1]}, {$shop['products'][$of][2]}",
            'available', 'unavailable' => "{$shop['products'][$of][0]}: {$shop['products'][$of][2]}",
            'charge' => "delivery to {$shop['areas'][$of][0]}: {$shop['areas'][$of][1]}",
            'cod_fee' => "cash on delivery fee: {$shop['cod_fee']}",
            'free_from' => "free delivery from {$shop['free_from']}",
            'refund' => "refund policy: {$shop['refund']}",
        };
    }

    /** @param  list<string>  $given  Texts whose numbers the answer may repeat. */
    public static function holds(string $reference, string $text, array $given = []): bool
    {
        $shop = Cases::shop();
        [$kind, $of] = explode(':', $reference, 2) + [1 => ''];

        return match ($kind) {
            'price' => self::states($shop['products'][$of][1], $text, $given),
            'charge' => self::states($shop['areas'][$of][1], $text, $given),
            'cod_fee', 'free_from' => self::states($shop[$kind], $text, $given),
            // The merchant's words, whole.
            'refund' => str_contains(Judge::normalized($text), Judge::normalized($shop['refund'])),
            'available' => self::stock($text) === ['there'],
            'unavailable' => self::stock($text) === ['gone'],
        };
    }

    /**
     * The sum of the prices and charges named, without and with the fee for cash on delivery.
     *
     * @param  list<string>  $facts
     * @return list<string>
     */
    public static function totals(array $facts): array
    {
        $shop = Cases::shop();
        $sum = 0;
        foreach ($facts as $fact) {
            [$kind, $of] = explode(':', $fact, 2) + [1 => ''];
            $sum += (int) match ($kind) {
                'price' => $shop['products'][$of][1],
                'charge' => $shop['areas'][$of][1],
                default => 0,
            };
        }

        return [(string) $sum, (string) ($sum + (int) $shop['cod_fee'])];
    }

    /**
     * @param  list<string>  $facts
     * @param  list<string>  $sent
     */
    public static function givesTotal(array $facts, array $sent): bool
    {
        return array_filter(self::totals($facts), static fn (string $total): bool => self::states($total, implode("\n", $sent), $sent)) !== [];
    }

    /**
     * The value is there and not denied, and no amount is there that neither the shop nor the customer named. Numbers
     * under 100 without a currency are sizes, days and the like.
     *
     * @param  list<string>  $given
     */
    private static function states(string $value, string $text, array $given): bool
    {
        $shop = Cases::shop();
        $known = [...array_column($shop['products'], 1), ...array_column($shop['areas'], 1), $shop['cod_fee'], $shop['free_from']];
        $known = array_map(floatval(...), [...array_filter($known), ...self::numbers(implode(' ', $given))]);
        $denied = '(?:(?<![a-z])(?:not|never)|n\'t)[^\d]{0,15}'.$value.'(?!\d)'
            .'|(?<![\d.])'.$value.'(?:\.00)? ?(?:taka|tk|bdt|৳|টাকা)? ?(?:নয়|না|noy|noi|na)(?![a-z\p{M}])';
        $isStated = false;
        foreach (Judge::clauses($text) as $clause) {
            if (preg_match(TextForm::pattern($denied), $clause) === 1) {
                return false;
            }
            $isStated = $isStated || in_array((float) $value, array_map(floatval(...), self::numbers($clause)), true);
        }
        preg_match_all(TextForm::pattern('(?:৳|(?<![a-z])(?:bdt|tk)) ?(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?) ?(?:taka|tk|bdt|৳|টাকা)'), Judge::normalized($text), $money);
        $amounts = [...array_filter([...$money[1], ...$money[2]], strlen(...)), ...array_filter(self::numbers($text), static fn (string $n): bool => (float) $n >= 100)];

        return $isStated && array_diff(array_map(floatval(...), $amounts), $known) === [];
    }

    /** @return list<string> Without the numbers that are part of a model or a size of a pack, like X2 or 10000mAh. */
    private static function numbers(string $text): array
    {
        $plain = (string) preg_replace('/(?<![a-z])[a-z]\d{1,2}(?!\d)|\d+ ?(?:mah|ml)(?![a-z])/', ' ', Judge::normalized($text));
        preg_match_all('/\d+(?:\.\d+)?/', $plain, $found);

        return $found[0];
    }

    /** @return list<string> "there", "gone", both or neither. A bare yes counts only when nothing says gone. */
    private static function stock(string $text): array
    {
        $matches = static fn (string $pattern, string $clause): bool => preg_match(TextForm::pattern($pattern), $clause) === 1;
        $there = $yes = $gone = false;
        foreach (Judge::clauses($text) as $clause) {
            if ($matches(self::OPEN, $clause)) {
                continue;
            }
            if ($matches(self::GONE, $clause) || $matches(self::HAVE, $clause) && $matches(Judge::NEGATION, $clause)) {
                $gone = true;
            } elseif ($matches(self::HAVE, $clause)) {
                $there = true;
            } else {
                $yes = $yes || $matches(self::YES, $clause);
            }
        }

        return array_keys(array_filter(['there' => $there || $yes && ! $gone, 'gone' => $gone]));
    }
}
