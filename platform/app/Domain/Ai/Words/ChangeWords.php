<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

/**
 * What makes a typed yes unclear: a number, a question, or a word such as "but" or "no". This list can only stop an
 * order, never make one.
 */
final class ChangeWords
{
    private const LATIN = 'but|however|except|instead|change|wait|no|not|don\'t|kintu|tobe|na|nah|nai|bodle|bodlan|bodlate'
        .'|how|when|what|why|where|which|koto|kobe|keno|kivabe|kothay';

    private const BANGLA = 'কিন্তু|তবে|না|নয়|নাই|নেই|বদল|বদলান|বদলাতে|পরিবর্তন|কত|কবে|কেন|কি|কী|কিভাবে|কীভাবে|কোথায়|কোন';

    public static function stopsYes(string $message): bool
    {
        return self::stops($message, self::LATIN.'|cancel', self::BANGLA.'|বাতিল');
    }

    /** For a yes to "cancel?": the word cancel belongs to it, "keep it" does not, nor does another number. */
    public static function stopsCancel(string $message, int $orderId): bool
    {
        $rest = (string) preg_replace('/(?<![\p{N}])'.$orderId.'(?![\p{N}])/u', ' ', TextForm::of($message));

        return self::stops($rest, self::LATIN.'|keep|thak|rakhen|rakhun|rakho', self::BANGLA.'|থাক|রাখেন|রাখুন|রাখো');
    }

    private static function stops(string $message, string $latin, string $bangla): bool
    {
        $text = TextForm::of($message);
        $words = '(?<![a-z])(?:'.$latin.')(?![a-z])|(?<![\p{L}\p{M}])(?:'.$bangla.')(?![\p{L}\p{M}])';

        return preg_match('/[\p{N}?؟]/u', $text) === 1 || preg_match(TextForm::pattern($words), $text) === 1;
    }
}
