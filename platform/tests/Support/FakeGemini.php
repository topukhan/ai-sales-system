<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Process\Process;

/** The server of fake-gemini.php: a process of its own that is asked over HTTP, like the real one. */
final class FakeGemini
{
    private static ?self $running = null;

    private function __construct(private readonly string $folder, private readonly Process $process, public readonly string $url) {}

    /** Running, and with nothing left from the test before. */
    public static function fresh(): self
    {
        self::$running ??= self::start();
        foreach (['requests', 'plan', 'issued'] as $file) {
            @unlink(self::$running->folder."/{$file}");
        }

        return self::$running;
    }

    /** @param  array<string, mixed>  ...$steps  What happens to the next requests. See fake-gemini.php. */
    public function plan(array ...$steps): void
    {
        file_put_contents("{$this->folder}/plan", json_encode($steps, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public static function reply(string $text, string $topic = 'other'): array
    {
        return ['do' => 'reply', 'text' => $text, 'topic' => $topic];
    }

    /**
     * @param  array{0: string, 1?: array<string, mixed>}  ...$calls  Name and arguments, all in one answer.
     * @return array<string, mixed>
     */
    public static function calls(array ...$calls): array
    {
        return ['do' => 'call', 'calls' => array_map(static fn (array $call): array => ['name' => $call[0], 'args' => (object) ($call[1] ?? [])], $calls)];
    }

    /**
     * @param  ?array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function status(int $status, ?array $body = null): array
    {
        return ['do' => 'status', 'status' => $status, 'body' => $body];
    }

    /** @return list<array{method: string, target: string, key: string, raw: string, body: array<string, mixed>, refused: ?string}> */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) @file_get_contents("{$this->folder}/requests")));

        return array_values(array_map(static function (string $line): array {
            $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            return [...$request, 'raw' => $request['body'], 'body' => (array) json_decode($request['body'], true)];
        }, $lines));
    }

    /** @return list<array{name: string, response: array<string, mixed>}> The results of tools in one request. */
    public function results(int $request): array
    {
        $parts = array_merge(...array_column($this->requests()[$request]['body']['contents'], 'parts'));

        return array_values(array_column($parts, 'functionResponse'));
    }

    private static function start(): self
    {
        $folder = storage_path('framework/testing/gemini-'.getmypid().'-'.bin2hex(random_bytes(4)));
        mkdir($folder, 0777, true);
        $process = new Process([PHP_BINARY, __DIR__.'/fake-gemini.php', $folder]);
        $process->setTimeout(null);
        $process->start();
        register_shutdown_function(static function () use ($process, $folder): void {
            $process->stop(0);
            array_map(unlink(...), glob("{$folder}/*") ?: []);
            @rmdir($folder);
        });
        FakeMeta::waitUntil(static fn (): bool => is_file("{$folder}/port"));

        return new self($folder, $process, 'http://127.0.0.1:'.trim((string) file_get_contents("{$folder}/port")));
    }
}
