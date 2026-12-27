<?php

declare(strict_types=1);

namespace App\Domain\Ai\Services;

final class PostOutputPolicyGuard
{
    /** @var array<string, string> */
    private const FORBIDDEN_PATTERNS = [
        'payment_verified_claim' => '/\b(payment\s+(is\s+)?(verified|confirmed|approved)|advance\s+received|paid\s+successfully)\b/i',
        'unbacked_refund_approval' => '/\b(refund\s+(is\s+)?(approved|confirmed|guaranteed|processed)|we\s+will\s+refund\s+your\s+money|money\s+back\s+guaranteed)\b/i',
        'unbacked_discount_promise' => '/\b(\d+\s*%\s*(off|discount)|special\s+discount\s+for\s+you|free\s+of\s+charge)\b/i',
    ];

    /** @return array{allowed: bool, violation: ?string} */
    public function inspect(string $replyText): array
    {
        $trimmed = trim($replyText);
        if ($trimmed === '') {
            return ['allowed' => false, 'violation' => 'empty_reply'];
        }

        foreach (self::FORBIDDEN_PATTERNS as $code => $pattern) {
            if (preg_match($pattern, $trimmed) === 1) {
                return ['allowed' => false, 'violation' => $code];
            }
        }

        return ['allowed' => true, 'violation' => null];
    }
}
