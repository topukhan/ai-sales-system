<?php

declare(strict_types=1);

namespace App\Domain\Conversations;

/** A long text as several messages, because a channel refuses a long one. No word is changed or left out. */
final class MessageParts
{
    /** @return list<string> */
    public static function of(string $text, int $longest = 2000): array
    {
        $parts = [];
        while (mb_strlen($text) > $longest) {
            $head = mb_substr($text, 0, $longest + 1);
            $cut = false;
            foreach (["\n", ' '] as $break) {
                $cut = mb_strrpos($head, $break);
                if ($cut !== false && $cut > intdiv($longest, 2)) {
                    break;
                }
                $cut = false;
            }
            $cut = $cut === false ? $longest : $cut;
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }

        return $text === '' ? $parts : [...$parts, $text];
    }
}
