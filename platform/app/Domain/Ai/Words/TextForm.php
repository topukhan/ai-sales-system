<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

use App\Domain\Catalog\SearchText;
use Normalizer;

/** One way of writing a text before it is compared with the word lists. */
final class TextForm
{
    /** Lower case, Latin digits, one Unicode spelling of Bangla letters, no invisible characters, one space. */
    public static function of(string $text): string
    {
        $plain = Normalizer::normalize($text, Normalizer::FORM_KC);
        $plain = (string) preg_replace('/\p{Cf}/u', '', $plain === false ? mb_scrub($text) : $plain);

        return SearchText::of(str_replace(['’', '‘', '`'], "'", $plain));
    }

    /**
     * A pattern of a word list. It is brought into the same spelling as the texts, for example ড় as two code points.
     * Latin words are written in lower case.
     */
    public static function pattern(string $words): string
    {
        return '~'.Normalizer::normalize($words, Normalizer::FORM_C).'~u';
    }
}
