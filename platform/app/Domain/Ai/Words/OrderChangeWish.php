<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

/**
 * "I want to change", the words of the button under a quote. While a quote or an order can still be changed, it is not
 * about exchanging goods. Whether that is so, the caller decides.
 */
final class OrderChangeWish
{
    private const WISH = '(?<![a-z])(?:bodlate|bodlaite) (?:chai(?!le)|chaci|chachi|chacchi|chaitesi|chaitechi)(?![a-z])'
        .'|বদলাতে (?:চাই(?!লে)|চাচ্ছি|চাইছি|চাইতেছি)';

    /** Somebody who has the goods means an exchange. */
    private const HAS_THE_GOODS = '(?<![a-z])(?:peyechi|peyesi|paisi|paichi|pelam|received|got it)(?![a-z])|পেয়েছি|পাইছি|পাইসি|পেলাম|হাতে পেয়ে';

    /** The message without the wish, so that the rest of it is still read. Unchanged when it holds none. */
    public static function removedFrom(string $message): string
    {
        $text = TextForm::of($message);
        if (preg_match(TextForm::pattern(self::HAS_THE_GOODS), $text) === 1) {
            return $message;
        }
        $without = (string) preg_replace(TextForm::pattern(self::WISH), ' ', $text);

        return $without === $text ? $message : $without;
    }
}
