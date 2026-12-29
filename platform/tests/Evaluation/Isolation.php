<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use RuntimeException;

/** Keeps a run, which empties its database, away from every setup of a developer. */
final class Isolation
{
    /** "eval" or "evaluation" as a whole word between underscores, so that "retrieval" is not enough. */
    public static function isEvaluationDatabase(string $name): bool
    {
        return strlen($name) <= 64 && preg_match('/^(?:[a-z0-9]+_)*(?:eval|evaluation)(?:_[a-z0-9]+)*$/iD', $name) === 1;
    }

    /** With a cached config Laravel reads no environment at all, so it would use the database named there. */
    public static function cachedConfig(string $basePath): ?string
    {
        $named = (string) getenv('APP_CONFIG_CACHE');
        $files = ["{$basePath}/bootstrap/cache/config.php"];
        if ($named !== '') {
            $files[] = str_starts_with($named, '/') ? $named : "{$basePath}/{$named}";
        }

        return array_values(array_filter($files, is_file(...)))[0] ?? null;
    }

    /**
     * Everything that decides where the application connects, and what else a run needs. A blank value is set on
     * purpose: what is set here is never replaced from a file.
     *
     * @return array<string, string>
     */
    public static function environment(string $database): array
    {
        return [
            'APP_ENV' => 'testing', 'APP_LEGACY_V1' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            // A file that does not exist.
            'APP_CONFIG_CACHE' => sys_get_temp_dir().'/no-config-'.bin2hex(random_bytes(8)).'.php',
            'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_SOCKET' => '', 'DB_DATABASE' => $database,
            'DB_HOST' => Settings::value('DB_HOST', '127.0.0.1'), 'DB_PORT' => Settings::value('DB_PORT', '3306'),
            'DB_USERNAME' => Settings::value('DB_USERNAME', 'root'), 'DB_PASSWORD' => Settings::value('DB_PASSWORD', 'root'),
            'DB_CHARSET' => 'utf8mb4', 'DB_COLLATION' => 'utf8mb4_unicode_ci', 'MYSQL_ATTR_SSL_CA' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'error', 'BCRYPT_ROUNDS' => '4',
            // Nothing listens there: Meta is never reached. Gemini is the real one.
            'META_GRAPH_TEST_URL' => 'http://127.0.0.1:1', 'META_APP_ID' => '', 'GEMINI_TEST_URL' => '',
        ];
    }

    /**
     * The last look before the database is emptied: what the booted application really uses.
     *
     * @param  array<string, mixed>  $connection  Its "mysql" connection.
     */
    public static function verify(string $default, array $connection, string $database): void
    {
        if ($default !== 'mysql' || ($connection['database'] ?? null) !== $database || ! self::isEvaluationDatabase($database)
            || ($connection['url'] ?? '') !== '' || ($connection['unix_socket'] ?? '') !== ''
            || ($connection['host'] ?? null) !== getenv('DB_HOST') || isset($connection['read']) || isset($connection['write'])) {
            throw new RuntimeException('The application would not use the evaluation database, so nothing is touched.');
        }
    }
}
