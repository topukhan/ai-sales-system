<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use SensitiveParameter;

/** All that may be shown of a stored secret. */
final class SecretPreview
{
    private const SHOW_END_FROM_LENGTH = 16;

    /** @return array{is_set: bool, last_four: ?string} */
    public static function of(#[SensitiveParameter] ?string $secret): array
    {
        return [
            'is_set' => (string) $secret !== '',
            'last_four' => strlen((string) $secret) >= self::SHOW_END_FROM_LENGTH ? substr((string) $secret, -4) : null,
        ];
    }
}
