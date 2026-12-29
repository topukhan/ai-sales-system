<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

/**
 * What makes a typed yes unclear: a number, a question, or a word such as "but" or "no". This list can only stop an
 * order, never make one.
 */
final class ChangeWords
{
    private const LATIN = 'but|however|except|instead|change|cancel|wait|no|not|don\'t|kintu|tobe|na|nah|nai|bodle|bodlan|bodlate'
        .'|how|when|what|why|where|which|koto|kobe|keno|kivabe|kothay';

    private const BANGLA = 'কিন্তু|তবে|না|নয়|নাই|নেই|বদল|বদলান|বদলাতে|বাতিল|পরিবর্তন|কত|কবে|কেন|কি|কী|কিভাবে|কীভাবে|কোথায়|কোন';

    public static function stopsYes(string $message): bool
    {
        $text = TextForm::of($message);
        $words = '(?<![a-z])(?:'.self::LATIN.')(?![a-z])|(?<![\p{L}\p{M}])(?:'.self::BANGLA.')(?![\p{L}\p{M}])';

        return preg_match('/[\p{N}?؟]/u', $text) === 1 || preg_match(TextForm::pattern($words), $text) === 1;
    }
}
