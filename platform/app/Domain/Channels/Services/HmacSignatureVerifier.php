<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

final class HmacSignatureVerifier
{
    public function verifySha256(string $payload, ?string $signatureHeader, ?string $secret): bool
    {
        if ($secret === null || $secret === '' || $signatureHeader === null || ! str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $payload, $secret);

        return hash_equals($expected, $signatureHeader);
    }

    public function verifyTimestampedSha256(
        string $rawBody,
        ?string $timestampHeader,
        ?string $signatureHeader,
        ?string $secret,
        int $maxSkewSeconds = 300,
        ?int $nowTimestamp = null,
    ): bool {
        if ($timestampHeader === null || ! ctype_digit(trim($timestampHeader))) {
            return false;
        }

        $timestamp = (int) trim($timestampHeader);
        $now = $nowTimestamp ?? time();
        if (abs($now - $timestamp) > $maxSkewSeconds) {
            return false;
        }

        return $this->verifySha256("{$timestamp}.{$rawBody}", $signatureHeader, $secret);
    }
}
