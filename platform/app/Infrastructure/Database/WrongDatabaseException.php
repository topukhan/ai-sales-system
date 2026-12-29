<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use RuntimeException;

final class WrongDatabaseException extends RuntimeException
{
    /** @param  list<string>  $foundTables */
    public static function forTables(bool $legacyMode, string $connection, string $database, array $foundTables, bool $isMixed): self
    {
        $fix = $isMixed
            ? 'This database holds tables of both versions, so neither mode may change it. Set DB_DATABASE to an empty database.'
            : sprintf(
                'Set DB_DATABASE (or --database) to an empty or %s database, or set APP_LEGACY_V1=%s if you meant to run %s.',
                self::version($legacyMode),
                $legacyMode ? 'false' : 'true',
                self::version(! $legacyMode),
            );

        return new self(sprintf(
            'Stopped before changing anything. Database [%s] on connection [%s] holds %s tables: %s. %s Fix: %s',
            $database,
            $connection,
            self::version(! $legacyMode),
            implode(', ', $foundTables),
            self::describeMode($legacyMode),
            $fix,
        ));
    }

    public static function forPath(bool $legacyMode, string $path): self
    {
        return new self(sprintf(
            'Stopped before changing anything. The path [%s] holds %s migrations. %s Fix: remove --path, or set APP_LEGACY_V1=%s if you meant to run %s.',
            $path,
            self::version(! $legacyMode),
            self::describeMode($legacyMode),
            $legacyMode ? 'false' : 'true',
            self::version(! $legacyMode),
        ));
    }

    private static function describeMode(bool $legacyMode): string
    {
        return sprintf('The app runs in %s mode (APP_LEGACY_V1=%s).', self::version($legacyMode), $legacyMode ? 'true' : 'false');
    }

    private static function version(bool $legacy): string
    {
        return $legacy ? 'v1' : 'v2';
    }
}
