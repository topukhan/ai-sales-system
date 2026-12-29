<?php

declare(strict_types=1);

namespace App\Domain\Ai\Checks;

use App\Domain\Ai\Words\TextForm;

/** Every number in a text of the AI must be a known fact of the turn (ADR 0010 §4). */
final class NumberCheck
{
    private const CURRENCY = '(?:৳|\$|₹|/-|/=|(?<![a-z])(?:tk|taka|bdt|usd|rs|dollars?)(?![a-z])|টাকা|ডলার)';

    /** Words after which a number is an amount, with or without a currency. */
    private const PRICE_WORD = '(?:(?<![a-z])(?:price|prices|cost|costs|charge|fee|dam|daam)|দাম|মূল্য|চার্জ|ফি(?![\p{L}\p{M}]))';

    private const MULTIPLIER = '(?:(?<![a-z])(?:hazar|hajar|thousand|lakh|lac|crore)(?![a-z])|হাজার|লাখ|লক্ষ|কোটি)';

    /** An amount written in words cannot be compared, so it is not allowed beside a currency. */
    private const IN_WORDS = '(?:(?<![a-z])(?:one|two|three|four|five|six|seven|eight|nine|ten|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|(?:ek|dui|tin|char|pach|paanch|choy|sat|at|noy|dosh) ?(?:sho|so)?|egaro|baro|tero|choddo|ponero|sholo|sotero|atharo|unish|bish|ekush|baish|teish|chobbish|pochish|ponchish|tirish|trish|chollish|ponchash|shat|sottor|ashi|nobboi|hazar|hajar|lakh)'
        .'|(?<![\p{L}\p{M}])(?:(?:এক|দুই|দু|তিন|চার|পাঁচ|ছয়|ছ|সাত|আট|নয়|ন|দেড়|আড়াই)(?:শ|শো|শত)|এক|দুই|তিন|চার|পাঁচ|ছয়|সাত|আট|নয়|দশ|বিশ|ত্রিশ|চল্লিশ|পঞ্চাশ|ষাট|সত্তর|আশি|নব্বই|শত|এগারো?|বারো?|তেরো?|চৌদ্দ|পনেরো?|ষোলো?|সতেরো?|আঠারো?|ঊনিশ|উনিশ|একুশ|বাইশ|তেইশ|চব্বিশ|পঁচিশ|পচিশ|ছাব্বিশ|সাতাশ|আটাশ'
        // The rest up to 99 share their endings.
        .'|[\p{L}\p{M}]+(?:ত্রিশ|ল্লিশ|ান্ন|ষট্টি|ত্তর|াশি|নব্বই)|হাজার|লাখ))';

    public static function hasUnknown(string $text, KnownNumbers $known): bool
    {
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = TextForm::of($line);
            // "1. Shirt" numbers a list.
            $line = (string) preg_replace(TextForm::pattern('^[*•-]? ?\d{1,2}[.)।] (?!'.self::CURRENCY.')'), '', $line);
            if (self::lineHasUnknown($line, $known)) {
                return true;
            }
        }

        return false;
    }

    private static function lineHasUnknown(string $line, KnownNumbers $known): bool
    {
        if (preg_match(TextForm::pattern(self::IN_WORDS.' ?'.self::CURRENCY), $line) === 1) {
            return true;
        }
        preg_match_all('/'.KnownNumbers::PATTERN.'/', $line, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$number, $at]) {
            $before = substr($line, 0, $at);
            $after = substr($line, $at + strlen($number));
            // A multiplied number is another number than the one written.
            if (preg_match(TextForm::pattern('^ ?(?:'.self::MULTIPLIER.'|k ?'.self::CURRENCY.')'), $after) === 1) {
                return true;
            }
            if (! (self::isAmount($before, $after) ? $known->isAmount($number) : $known->isKnown($number))) {
                return true;
            }
        }

        // Digits of other scripts and signs such as ½ cannot be compared.
        return preg_match('/\p{N}/u', (string) preg_replace('/[0-9]/', '', $line)) === 1;
    }

    private static function isAmount(string $before, string $after): bool
    {
        return preg_match(TextForm::pattern('^ ?\.? ?'.self::CURRENCY), $after) === 1
            || preg_match(TextForm::pattern('(?:'.self::CURRENCY.')\.? ?[:=-]? ?$'), $before) === 1
            || preg_match(TextForm::pattern(self::PRICE_WORD.'(?:টা)? ?(?:is|:|=|-|হলো|হচ্ছে|মাত্র|only|just|matro)? ?$'), $before) === 1;
    }
}
