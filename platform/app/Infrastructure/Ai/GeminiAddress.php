<?php

declare(strict_types=1);

namespace App\Infrastructure\Ai;

/**
 * Where requests with Gemini keys go. That is Google, except on a developer's computer or in a test, where a server on
 * the same machine can stand in for it. Anywhere else the other address is ignored, so no mistake can send keys away.
 */
final class GeminiAddress
{
    private const REAL = 'https://generativelanguage.googleapis.com/v1beta';

    public static function base(): string
    {
        return self::isTestAddressAllowed() ? self::wanted() : self::REAL;
    }

    /** @return list<string> */
    public static function problems(): array
    {
        return match (true) {
            self::wanted() === '' => [],
            self::isTestAddressAllowed() => ['GEMINI_TEST_URL is set. Nothing reaches the real Gemini.'],
            default => ['GEMINI_TEST_URL is ignored. It works only with APP_ENV=local or testing, and only for http://127.0.0.1 with a port.'],
        };
    }

    private static function isTestAddressAllowed(): bool
    {
        return app()->environment('local', 'testing') && preg_match('#^http://127\.0\.0\.1:\d{1,5}$#D', self::wanted()) === 1;
    }

    private static function wanted(): string
    {
        return trim((string) config('assistant.gemini_test_url'));
    }
}
