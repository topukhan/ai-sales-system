<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use Symfony\Component\Process\Process;

/**
 * A throw-away database for tests that run the real `php artisan`, never the suite's own database.
 * The process ID and a random part keep parallel runs apart.
 */
final class SeparateDatabase
{
    public readonly string $name;

    private readonly PDO $server;

    /** @param  array<string, mixed>  $config  A database.connections entry. */
    public function __construct(private readonly array $config)
    {
        $this->name = sprintf('ai_sales_cli_%d_%s', getmypid(), bin2hex(random_bytes(3)));
        $this->server = new PDO(
            "mysql:host={$config['host']};port={$config['port']};charset=utf8mb4",
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $this->server->exec("CREATE DATABASE `{$this->name}`");
        $this->server->exec("USE `{$this->name}`");
    }

    public function drop(): void
    {
        $this->server->exec("DROP DATABASE IF EXISTS `{$this->name}`");
    }

    /**
     * Runs the real command line application in its own process.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    public function artisan(bool $legacyMode, array $arguments, array $env = []): Process
    {
        $process = new Process([PHP_BINARY, 'artisan', ...$arguments, '--no-interaction', '--no-ansi'], base_path(), [
            'APP_ENV' => 'local',
            'APP_LEGACY_V1' => $legacyMode ? 'true' : 'false',
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_HOST' => (string) $this->config['host'],
            'DB_PORT' => (string) $this->config['port'],
            'DB_DATABASE' => $this->name,
            'DB_USERNAME' => (string) $this->config['username'],
            'DB_PASSWORD' => (string) $this->config['password'],
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'null',
            ...$env,
        ]);
        $process->setTimeout(120);
        $process->run();

        return $process;
    }

    public function execute(string $sql): void
    {
        $this->server->exec($sql);
    }

    /** @return list<array<string, mixed>> */
    public function select(string $sql): array
    {
        return $this->server->query($sql)->fetchAll();
    }

    /** @return list<string> Sorted table names. */
    public function tables(): array
    {
        $tables = $this->server->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        sort($tables);

        return $tables;
    }

    /** @return array<string, array{definition: string, rows: list<array<string, mixed>>}> Every table with every row. */
    public function snapshot(): array
    {
        $snapshot = [];
        foreach ($this->tables() as $table) {
            $snapshot[$table] = [
                'definition' => (string) $this->select("SHOW CREATE TABLE `{$table}`")[0]['Create Table'],
                'rows' => $this->select("SELECT * FROM `{$table}`"),
            ];
        }

        return $snapshot;
    }
}
