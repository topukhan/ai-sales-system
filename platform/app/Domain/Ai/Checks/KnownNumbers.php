<?php

declare(strict_types=1);

namespace App\Domain\Ai\Checks;

use App\Domain\Ai\Words\TextForm;

/**
 * The numbers one turn may say. An amount of money must be a price, charge or fee that the server itself holds. Any
 * other number may also stand in a name, a code, a description or a message of the customer.
 */
final class KnownNumbers
{
    public const PATTERN = '(?:\d{1,3}(?:,\d{3})+(?!\d)|\d{1,2}(?:,\d{2})+,\d{3}(?!\d)|\d+)(?:\.\d+)?';

    /** Values under these keys are amounts of the shop: of a tool result or of the shop's facts. */
    private const MONEY_KEYS = ['price', 'amount', 'delivery_charge', 'extra_fee', 'for_orders_from', 'answer'];

    /** Not facts for a customer: an internal ID, and a question that the model wrote itself. */
    private const IGNORED_KEYS = ['product_id', 'question'];

    /** @var array<string, true> */
    private array $money = [];

    /** @var array<string, true> */
    private array $other = [];

    /** @param  array<array-key, mixed>  $facts  Walked to any depth. */
    public function addFacts(array $facts, string $under = ''): void
    {
        foreach ($facts as $key => $value) {
            $name = is_int($key) ? $under : $key;
            if (in_array($name, self::IGNORED_KEYS, true)) {
                continue;
            }
            if (is_array($value)) {
                $this->addFacts($value, (string) $name);
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $isMoney = in_array($name, self::MONEY_KEYS, true);
                foreach ($this->numbersIn((string) $value) as $number) {
                    $isMoney ? $this->money[$number] = true : $this->other[$number] = true;
                }
            }
        }
    }

    /** What the customer wrote is no price of the shop. */
    public function addCustomerText(string $text): void
    {
        foreach ($this->numbersIn($text) as $number) {
            $this->other[$number] = true;
        }
    }

    public function isAmount(string $number): bool
    {
        return isset($this->money[self::canonical($number)]);
    }

    public function isKnown(string $number): bool
    {
        return $this->isAmount($number) || isset($this->other[self::canonical($number)]);
    }

    /** 1,50,000 and 150,000 and 150000.00 are one number. */
    private static function canonical(string $number): string
    {
        $number = str_replace(',', '', $number);
        if (str_contains($number, '.')) {
            $number = rtrim(rtrim($number, '0'), '.');
        }
        $short = ltrim($number, '0');

        return $short === '' || $short[0] === '.' ? "0{$short}" : $short;
    }

    /** @return list<string> */
    private function numbersIn(string $text): array
    {
        preg_match_all('/'.self::PATTERN.'/', TextForm::of($text), $found);

        return array_map(self::canonical(...), $found[0]);
    }
}
