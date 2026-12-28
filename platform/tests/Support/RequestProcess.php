<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use RuntimeException;
use Symfony\Component\Process\Process;

/** A person who logs in and sends requests from a separate PHP process, with a separate database connection. */
final class RequestProcess
{
    private readonly Process $process;

    /** @param  list<array{string, string, array<string, mixed>}>  $requests  [method, uri, data], sent after logging in. */
    public function __construct(User $user, array $requests)
    {
        $database = config('database.connections.mysql');
        $login = ['POST', '/login', ['email' => $user->email, 'password' => 'secret1234']];

        $this->process = new Process([PHP_BINARY, __DIR__.'/send-requests.php', json_encode([$login, ...$requests], JSON_THROW_ON_ERROR)], base_path(), [
            'APP_ENV' => 'testing',
            'APP_LEGACY_V1' => 'false',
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
        ]);
        $this->process->setTimeout(60);
        $this->process->start();
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    /** @return array{status: int, body: string} The answer to the last request. The ones before it must have worked. */
    public function answer(): array
    {
        $this->process->wait();
        $answers = json_decode($this->process->getOutput(), true);
        if (! is_array($answers)) {
            throw new RuntimeException('No answer: '.$this->process->getOutput().$this->process->getErrorOutput());
        }

        $last = array_pop($answers);
        foreach ($answers as $index => $earlier) {
            if ($earlier['status'] >= 400) {
                throw new RuntimeException("Request {$index} before the last one failed: ".json_encode($earlier));
            }
        }

        return $last;
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
