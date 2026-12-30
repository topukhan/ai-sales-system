<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/** A person who logs in and sends requests from a separate PHP process, with a separate database connection. */
final class RequestProcess
{
    private readonly Process $process;

    /**
     * @param  ?User  $user  Null: a visitor who is not logged in.
     * @param  list<array{0: string, 1: string, 2: array<string, mixed>, 3?: array<string, string>}>  $requests  [method, uri, data, server values], sent after logging in.
     * @param  array<string, string>  $environment
     */
    public function __construct(?User $user, array $requests, ?string $dieAt = null, array $environment = [])
    {
        $login = $user === null ? [] : [['POST', '/login', ['email' => $user->email, 'password' => 'secret1234']]];

        $this->process = new Process([PHP_BINARY, __DIR__.'/send-requests.php', json_encode([...$login, ...$requests], JSON_THROW_ON_ERROR), (string) $dieAt], base_path(), [...AppProcess::environment(), ...$environment]);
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

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
