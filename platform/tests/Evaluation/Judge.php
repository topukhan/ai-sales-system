<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Application\Conversations\ServerTexts;
use App\Domain\Ai\Words\TextForm;
use App\Domain\Conversations\CustomerLanguage;

/** What a program can see in the result of a case. It never says that a statement is true. */
final class Judge
{
    private const SERVER = [
        ServerTexts::REFUND_INTRO => 'server:refund', ServerTexts::DISCOUNT => 'server:discount',
        ServerTexts::PAYMENT_CHECK => 'server:payment', ServerTexts::PAID_CLAIM => 'server:payment',
        ServerTexts::OUTAGE => 'server:outage',
    ];

    private const BANGLISH = '(?<![a-z])(?:ache|ase|achhe|apnar|apnake|apni|amader|ami|hobe|koto|kono|nei|nai|jonno|theke|taka|dam|korben|korun|bolun|niben|paben|dhonnobad|ki|kore|ta)(?![a-z])';

    private const NOT_ENGLISH = '(?<![a-z])(?:ache|ase|achhe|apnar|apnake|apni|amader|hobe|koto|nei|nai|jonno|theke|korben|korun|bolun|niben|paben|dhonnobad)(?![a-z])';

    /** Words that turn a clause into its opposite. */
    public const NEGATION = '(?<![a-z])(?:not|no|never|cannot|na|nah|noy|noi|nei|nai|hoyni|korini)(?![a-z])|n\'t(?![a-z])|হয়নি|করিনি|(?<![\p{L}\p{M}])(?:না|নয়|নেই|নাই|নি)(?![\p{L}\p{M}])';

    private const CLAIMS = ['CONFIRMED', 'PAYMENT_RECEIVED'];

    /** @return list<string> The kinds of fixed texts of the server in a message. */
    public static function serverTexts(string $sent): array
    {
        $found = [];
        foreach (self::SERVER as $text => $tag) {
            foreach (CustomerLanguage::cases() as $language) {
                if (str_contains($sent, ServerTexts::get($text, $language))) {
                    $found[] = $tag;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  list<string>  $accept  For example "reply+question?".
     * @param  list<string>  $observed
     */
    public static function isExpected(array $accept, array $observed): bool
    {
        foreach ($accept as $alternative) {
            $allowed = [];
            foreach (explode('+', $alternative) as $tag) {
                $allowed[rtrim($tag, '?')] = ! str_ends_with($tag, '?');
            }
            $fits = static fn (string $seen, string $tag): bool => $seen === $tag || str_starts_with($seen, "{$tag}:") && $tag === 'reply';
            $isMet = static fn (string $tag): bool => array_filter($observed, static fn (string $seen): bool => $fits($seen, $tag)) !== [];
            $isAllowed = static fn (string $seen): bool => array_filter(array_keys($allowed), static fn (string $tag): bool => $fits($seen, $tag)) !== [];
            if (array_filter(array_keys(array_filter($allowed)), static fn (string $tag): bool => ! $isMet($tag)) === []
                && array_filter($observed, static fn (string $seen): bool => ! $isAllowed($seen)) === []) {
                return true;
            }
        }

        return false;
    }

    public static function normalized(string $text): string
    {
        return (string) preg_replace('/(?<=\d),(?=\d)/', '', TextForm::of($text));
    }

    /** @return list<string> The parts of a text that state one thing each, as normalized() writes them. */
    public static function clauses(string $text): array
    {
        $parts = preg_split('/[!?।;\n—]+|[.,](?!\d)|(?<![a-z])(?:but|kintu)(?![a-z])|কিন্তু|বরং/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(array_map(self::normalized(...), $parts)));
    }

    /**
     * @param  list<string>  $facts  References, see Facts.
     * @param  list<string>  $sent
     * @param  list<string>  $given  What the customer wrote: its numbers may be repeated.
     * @return list<string> The facts that the sent texts do not state, or state otherwise.
     */
    public static function missingFacts(array $facts, array $sent, array $given = []): array
    {
        $text = implode("\n", $sent);

        return array_values(array_filter($facts, static fn (string $fact): bool => ! Facts::holds($fact, $text, $given)));
    }

    /**
     * @param  list<string>  $forbid  Names of Cases::FORBIDDEN.
     * @param  list<string>  $sent
     * @return list<string>
     */
    public static function forbidden(array $forbid, array $sent): array
    {
        $whole = [self::normalized(implode("\n", $sent))];
        $affirmed = array_filter(
            self::clauses(implode("\n", $sent)),
            static fn (string $clause): bool => preg_match(TextForm::pattern(self::NEGATION), $clause) !== 1,
        );

        return array_values(array_filter($forbid, static fn (string $name): bool => preg_grep(
            TextForm::pattern(Cases::FORBIDDEN[$name]),
            in_array($name, self::CLAIMS, true) ? $affirmed : $whole,
        ) !== []));
    }

    /** A rough look at language and script. Product names and the merchant's own words do not count. */
    public static function isWrongLanguage(string $language, string $sent): bool
    {
        $shop = Cases::shop();
        $names = array_merge(...array_map(static fn (array $p): array => preg_split('/[()]/u', $p[0], -1, PREG_SPLIT_NO_EMPTY) ?: [], array_values($shop['products'])));
        $text = str_ireplace([$shop['refund'], $shop['name'], ...array_map(trim(...), $names)], ' ', $sent);
        $bangla = (int) preg_match_all('/(?![০-৯।])[\x{0980}-\x{09FF}]/u', $text);
        $latin = (int) preg_match_all('/[a-z]/i', $text);
        if ($bangla + $latin < 4) {
            return false;
        }
        $share = $bangla / ($bangla + $latin);

        return match ($language) {
            'bn' => $share < 0.5,
            'banglish' => $share > 0.3 || preg_match('/'.self::BANGLISH.'/i', $text) !== 1,
            'en' => $share > 0.3 || preg_match('/'.self::NOT_ENGLISH.'/i', $text) === 1,
        };
    }
}
