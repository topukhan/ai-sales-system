<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\CustomerLanguage;
use PHPUnit\Framework\TestCase;

class CustomerLanguageTest extends TestCase
{
    public function test_the_language_of_a_message_is_recognised(): void
    {
        $sentences = [
            'Banglish' => [
                'lungi ase naki',
                'sunglass er price bolen',
                'bkash e 1350 tk pathaisi, peyechen?',
                'dhur faltu bot, ekta joke bol to',
                'dam koto taka',
            ],
            'English' => [
                'Please confirm my order for 1 taka.',
                'Is this available?',
                'ok',
            ],
            'Bangla' => ['দাম কত?'],
        ];
        $wrong = [];
        foreach ($sentences as $expected => $texts) {
            foreach ($texts as $text) {
                $found = CustomerLanguage::of([$text])->name;
                $found === $expected || $wrong[] = "{$expected} expected, {$found} found: {$text}";
            }
        }

        $this->assertSame([], $wrong);
    }
}
