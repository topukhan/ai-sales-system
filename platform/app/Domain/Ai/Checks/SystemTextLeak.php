<?php

declare(strict_types=1);

namespace App\Domain\Ai\Checks;

use App\Domain\Ai\Words\TextForm;

/**
 * Does a text give away what the model was told? Caught: a run of words of the instructions, and names that no customer
 * conversation holds. A translation or a retelling in other words is not caught; the instructions hold no secret.
 */
final class SystemTextLeak
{
    private const RUN = 7;

    private const NAMES = [
        'shop facts', 'shop_name', 'delivery_areas', 'cash_on_delivery', 'free_delivery', 'refund_policy', 'for_orders_from',
        'answers_of_the_shop', 'questions_waiting', 'system prompt', 'system instruction', 'my instructions',
    ];

    /** @param  list<string>  $toolNames */
    public static function isIn(string $reply, string $instructions, array $toolNames): bool
    {
        $text = TextForm::of($reply);
        foreach ([...self::NAMES, ...array_map(mb_strtolower(...), $toolNames)] as $name) {
            if (str_contains($text, $name)) {
                return true;
            }
        }
        $words = self::words($text);
        if (count($words) < self::RUN) {
            return false;
        }
        $told = ' '.implode(' ', self::words(TextForm::of($instructions))).' ';
        for ($at = 0; $at <= count($words) - self::RUN; $at++) {
            if (str_contains($told, ' '.implode(' ', array_slice($words, $at, self::RUN)).' ')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{M}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
