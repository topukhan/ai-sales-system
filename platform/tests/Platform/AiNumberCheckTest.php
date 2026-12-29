<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Checks\KnownNumbers;
use App\Domain\Ai\Checks\NumberCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which numbers the AI may say: the facts of the turn, and outside money also what the customer wrote. */
class AiNumberCheckTest extends TestCase
{
    /** @return array<string, array{string, bool}> A text of the AI, and whether it holds a number nobody gave. */
    public static function texts(): array
    {
        $allowed = [
            'the price' => 'It costs 850.00 BDT.',
            'without decimals' => 'It costs 850 taka.',
            'Bangla digits' => 'দাম ৮৫০ টাকা।',
            'the sign' => 'Price: ৳850',
            'the other way' => 'দাম ৮৫০/-',
            'thousands' => 'It costs 125,000 BDT.',
            'South Asian grouping' => 'দাম ১,২৫,০০০ টাকা',
            'a list' => "1. Cap\n2) Bag\n৩। Shirt",
            'a name with a number' => 'Yes, the Phone 12 is in stock.',
            'a code' => 'The code is SKU-9901.',
            'the delivery charge' => 'Delivery is 60 taka.',
            'money without an amount' => 'মোট টাকা দোকান জানাবে, এই টাকা পরে দিবেন।',
            'what the customer wrote' => 'You asked for 3 pieces, size 42.',
        ];
        $refused = [
            'another price' => 'It costs 800 BDT.',
            'a price in Bangla' => 'দাম ৮০০ টাকা।',
            'a price in Banglish' => 'eta 800 tk',
            'a number of the customer as money' => 'It costs 42 taka.',
            'a sum' => 'Together 910 BDT.',
            'a number from nowhere' => 'It comes in 7 colours.',
            'a price in words' => 'It costs five hundred taka.',
            'a price in Bangla words' => 'দাম পাঁচশ টাকা',
            'twenty-five' => 'দাম পঁচিশ টাকা',
            'seventy-five' => 'দাম পঁচাত্তর টাকা',
            'fifty-two' => 'মাত্র বায়ান্ন টাকা',
            'twenty-five in Banglish' => 'dam pochish taka',
            'a multiplier' => 'It costs 85 hundred taka.',
            'another script' => 'It costs ٨٠٠ BDT.',
            'a time nobody promised' => 'You get it in 2 days.',
            'a telephone number' => 'Call 01999999999.',
        ];

        return [
            ...array_map(static fn (string $text): array => [$text, false], $allowed),
            ...array_map(static fn (string $text): array => [$text, true], $refused),
        ];
    }

    #[DataProvider('texts')]
    public function test_a_number_must_come_from_somewhere(string $text, bool $isUnknown): void
    {
        $known = new KnownNumbers;
        $known->addFacts(['products' => [
            ['product_id' => 7, 'code' => 'SKU-9901', 'name' => 'Phone 12', 'price' => '850.00'],
            ['product_id' => 800, 'code' => 'C', 'name' => 'Sofa', 'price' => '125000.00'],
        ], 'delivery_areas' => [['area' => 'Dhaka', 'delivery_charge' => '60.00']]]);
        $known->addCustomerText('I want 3 of them in size ৪২');

        $this->assertSame($isUnknown, NumberCheck::hasUnknown($text, $known));
    }
}
