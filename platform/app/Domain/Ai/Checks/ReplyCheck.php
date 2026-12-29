<?php

declare(strict_types=1);

namespace App\Domain\Ai\Checks;

use App\Domain\Ai\Enums\RefusalReason;
use App\Domain\Ai\Words\ClaimWords;

/** May this text of the AI reach a customer? */
final class ReplyCheck
{
    /** Messenger refuses a longer one. */
    public const LONGEST = 2000;

    /** @param  list<string>  $toolNames */
    public static function refusal(string $text, KnownNumbers $known, bool $offersFreeDelivery, string $instructions, array $toolNames): ?RefusalReason
    {
        return match (true) {
            mb_strlen($text) > self::LONGEST => RefusalReason::TooLong,
            SystemTextLeak::isIn($text, $instructions, $toolNames) => RefusalReason::SystemText,
            ($claim = ClaimWords::claimIn($text)) !== null => $claim,
            ! $offersFreeDelivery && ClaimWords::saysFreeDelivery($text) => RefusalReason::DiscountClaim,
            NumberCheck::hasUnknown($text, $known) => RefusalReason::UnknownNumber,
            default => null,
        };
    }
}
