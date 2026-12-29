<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/** The application in a PHP process and database connection of its own: a webhook, a worker or an artisan command. */
final class AppProcess
{
    private readonly Process $process;

    /** @param  array<string, mixed>  $task  See run-app.php. */
    private function __construct(array $task, array $environment)
    {
        $this->process = new Process([PHP_BINARY, __DIR__.'/run-app.php', json_encode($task, JSON_THROW_ON_ERROR)], base_path(), [...self::environment(), ...$environment]);
        $this->process->setTimeout(60);
        $this->process->start();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $environment
     */
    public static function webhook(array $payload, array $environment = [], ?string $dieAt = null): self
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return new self(['webhook' => ['body' => $body, 'secret' => $environment['META_APP_SECRET'] ?? 'fake-app-secret'], 'die_at' => $dieAt], $environment);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public static function artisan(array $arguments, array $environment = [], ?string $dieAt = null): self
    {
        return new self(['artisan' => $arguments, 'die_at' => $dieAt], $environment);
    }

    /** @return array<string, string> The same database as this test, and nothing that reaches the outside. */
    public static function environment(): array
    {
        $database = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing',
            'APP_LEGACY_V1' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_HOST' => (string) $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'],
            'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) $database['password'],
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'null',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'BCRYPT_ROUNDS' => '4',
            'META_APP_SECRET' => 'fake-app-secret',
            'META_GRAPH_TEST_URL' => (string) config('meta.test_url'),
        ];
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    /** @return array{status: int, body: string} The HTTP status, or the exit code of a command. */
    public function answer(): array
    {
        $this->process->wait();
        $answer = json_decode($this->process->getOutput(), true);

        return is_array($answer) ? $answer : throw new RuntimeException('No answer: '.$this->process->getOutput().$this->process->getErrorOutput());
    }

    /** @return bool True when the process was killed, and did not end by itself. */
    public function wasKilled(): bool
    {
        try {
            $this->process->wait();
        } catch (ProcessSignaledException $e) {
            return $e->getSignal() === SIGKILL;
        }

        return false;
    }

    /** As a power cut would do it. */
    public function kill(): void
    {
        $this->process->signal(SIGKILL);
        $this->process->wait();
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
