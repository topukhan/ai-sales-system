<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Words\ChangeWords;
use PHPUnit\Framework\Attributes\DataProvider;

/** The net under a typed yes: it can only stop an order, also when the model wrongly accepts. */
class YesButTest extends ChatOrderTestCase
{
    /** @return array<string, array{string}> */
    public static function notPlain(): array
    {
        return [
            'Bangla but' => ['হ্যাঁ, কিন্তু সাইজ বড় দিবেন'], 'Bangla number' => ['হ্যাঁ ২ টা'], 'Bangla no' => ['না'],
            'Banglish but' => ['ha kintu color ta kalo din'], 'Banglish no' => ['na thak'], 'Banglish question' => ['ha, kobe pabo'],
            'English but' => ['yes but make it blue'], 'English question' => ['yes, when will it come?'], 'English number' => ['yes 2 pieces'],
        ];
    }

    #[DataProvider('notPlain')]
    public function test_a_yes_with_something_more_orders_nothing(string $message): void
    {
        $this->asksForQuote();

        $this->says2($message, [[['acceptQuote']]]);

        $this->assertSame(0, $this->ordered());
        $this->assertCount(2, $this->meta->texts());
        $this->assertNotEmpty($this->lastButtons());
    }

    /** @return array<string, array{string}> */
    public static function plain(): array
    {
        return [
            'Bangla' => ['হ্যাঁ'], 'Bangla full' => ['জি, নিশ্চিত করছি।'], 'Banglish' => ['ha thik ache'], 'Banglish ji' => ['ji confirm korlam'],
            'English' => ['yes'], 'English full' => ['Yes, please confirm it. Thank you!'],
        ];
    }

    #[DataProvider('plain')]
    public function test_a_plain_yes_orders(string $message): void
    {
        $this->assertFalse(ChangeWords::stopsYes($message));
        $this->asksForQuote();

        $this->says2($message, [[['acceptQuote']]]);

        $this->assertSame(1, $this->ordered());
    }
}
