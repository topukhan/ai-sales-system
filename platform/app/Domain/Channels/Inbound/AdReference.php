<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/** Which advertisement or link brought the customer. Only these fields are kept. */
final class AdReference
{
    /** @return ?array<string, string> Null when there is nothing to keep. */
    public static function fromMessenger(mixed $referral): ?array
    {
        $referral = Untrusted::array($referral);
        $ad = Untrusted::array($referral['ads_context_data'] ?? null);

        return array_filter([
            'source' => Untrusted::text($referral['source'] ?? null, 64),
            'type' => Untrusted::text($referral['type'] ?? null, 64),
            'ad_id' => Untrusted::text($referral['ad_id'] ?? null, 128),
            'ref' => Untrusted::text($referral['ref'] ?? null, 2000),
            'title' => Untrusted::text($ad['ad_title'] ?? null, 500),
            'post_id' => Untrusted::text($ad['post_id'] ?? null, 128),
        ], static fn (string $value): bool => $value !== '') ?: null;
    }
}
