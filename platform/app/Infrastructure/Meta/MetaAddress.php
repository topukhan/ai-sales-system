<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

/**
 * Where requests with access tokens go. That is Meta, except on a developer's computer or in a test, where a server on
 * the same machine can stand in for it. Anywhere else the other address is ignored, so no mistake can send tokens away.
 */
final class MetaAddress
{
    private const REAL = 'https://graph.facebook.com';

    public static function base(): string
    {
        return self::isTestAddressAllowed() ? self::wanted() : self::REAL;
    }

    /** @return list<string> */
    public static function problems(): array
    {
        return match (true) {
            self::wanted() === '' => [],
            self::isTestAddressAllowed() => ['META_GRAPH_TEST_URL is set. Nothing reaches the real Meta.'],
            default => ['META_GRAPH_TEST_URL is ignored. It works only with APP_ENV=local or testing, and only for http://127.0.0.1 with a port.'],
        };
    }

    private static function isTestAddressAllowed(): bool
    {
        return app()->environment('local', 'testing') && preg_match('#^http://127\.0\.0\.1:\d{1,5}$#D', self::wanted()) === 1;
    }

    private static function wanted(): string
    {
        return trim((string) config('meta.test_url'));
    }
}
