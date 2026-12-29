<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

/** A customer says that money was sent. Only the shop can know, so the server answers this itself. */
final class PaidWords
{
    private const MONEY = '(?:(?<![a-z])(?:bkash|b-kash|nagad|rocket|taka|tk|money|payment|advance)|বিকাশ|নগদ|রকেট|টাকা|পেমেন্ট|অ্যাডভান্স|এডভান্স)';

    private const SENT = '(?:(?<![a-z])(?:paid|sent|pathaisi|pathaichi|pathiyechi|pathalam|pathiyesi|diyechi|diyesi|dichi|disi|dilam|korechi|korsi|korlam)(?![a-z])'
        .'|পাঠিয়েছি|পাঠাইছি|পাঠাইসি|পাঠালাম|দিয়েছি|দিছি|দিলাম|দিসি|করেছি|করছি|করলাম)';

    /** @return list<string> */
    private static function patterns(): array
    {
        return [
            self::MONEY.'[^।.?!\n]{0,40}'.self::SENT,
            self::SENT.'[^।.?!\n]{0,40}'.self::MONEY,
            '(?<![a-z])(?:i|we)(?: have|\'ve)? (?:already |just )?paid(?![a-z])',
            '(?<![a-z])(?:payment|advance) (?:is )?done(?![a-z])',
        ];
    }

    public static function saysPaid(string $message): bool
    {
        $text = TextForm::of($message);
        foreach (self::patterns() as $pattern) {
            if (preg_match(TextForm::pattern($pattern), $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
