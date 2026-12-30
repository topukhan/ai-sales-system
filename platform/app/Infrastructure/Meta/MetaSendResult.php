<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Meta\MetaErrors;
use App\Domain\Channels\Sending\SendOutcome;
use App\Domain\Channels\Sending\SendResult;
use Illuminate\Support\Facades\Log;

/** What the answer to one send request proves. The same for every channel of Meta. */
final class MetaSendResult
{
    /** @param  mixed  $messageId  As the answer names it. A yes without a usable ID proves nothing. */
    public static function of(MetaAnswer $answer, mixed $messageId, string $reference, string $channel): SendResult
    {
        if ($answer->isOk() && is_string($messageId) && $messageId !== '' && strlen($messageId) <= 191) {
            return SendResult::accepted($messageId);
        }

        $outcome = self::outcome($answer);
        $code = $answer->code() ?? 'no_message_id';
        Log::warning("A message was not accepted by {$channel}.", ['delivery' => $reference, 'outcome' => $outcome->name, 'code' => $code]);

        return SendResult::of($outcome, $code);
    }

    private static function outcome(MetaAnswer $answer): SendOutcome
    {
        return match (true) {
            $answer->error !== null => MetaErrors::outcome($answer->error, (int) $answer->status),
            $answer->neverLeft, $answer->status === 429 => SendOutcome::TryLater,
            // An answer without an error number says no only when it blames the request.
            $answer->status !== null && $answer->status >= 400 && $answer->status < 500 && $answer->status !== 408 => SendOutcome::Refused,
            default => SendOutcome::Unclear,
        };
    }
}
