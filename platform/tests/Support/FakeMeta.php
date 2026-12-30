<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;

/** The server of fake-meta.php: a process of its own that is asked over HTTP, like the real one. One for all tests of a run. */
final class FakeMeta
{
    public const APP_ID = '4242';

    private static ?self $running = null;

    private function __construct(private readonly string $folder, private readonly Process $process, public readonly string $url) {}

    /** Running, and with nothing left from the test before. */
    public static function fresh(): self
    {
        self::$running ??= self::start();
        foreach (['requests', 'plan', 'released', 'pages'] as $file) {
            @unlink(self::$running->folder."/{$file}");
        }

        return self::$running;
    }

    /** @param  array<string, mixed>  $facts  See the answers of debug_token in fake-meta.php. */
    public function knowsPage(string $page, string $token, array $facts = []): void
    {
        $pages = json_decode((string) @file_get_contents("{$this->folder}/pages"), true) ?? [];
        $pages[$token] = $facts + [
            'page' => $page, 'type' => 'PAGE', 'app_id' => self::APP_ID, 'scopes' => ['pages_messaging'], 'is_expired' => false, 'can_subscribe' => true,
        ];
        file_put_contents("{$this->folder}/pages", json_encode($pages, JSON_THROW_ON_ERROR));
    }

    /**
     * The token of a WhatsApp account and the numbers in it.
     *
     * @param  list<string>  $numbers
     * @param  array<string, mixed>  $facts  Also `per_page`: how many numbers one answer lists.
     */
    public function knowsAccount(string $account, array $numbers, string $token, array $facts = []): void
    {
        $this->knowsPage('', $token, $facts + [
            'account' => $account, 'numbers' => $numbers, 'type' => 'SYSTEM_USER', 'per_page' => 100,
            'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
        ]);
    }

    /** @param  array<string, mixed>  ...$steps  What happens to the next messages. See fake-meta.php. */
    public function plan(array ...$steps): void
    {
        file_put_contents("{$this->folder}/plan", json_encode($steps, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public static function refuse(int $code, ?int $subcode = null, int $status = 400): array
    {
        return ['do' => 'refuse', 'code' => $code, 'subcode' => $subcode, 'status' => $status];
    }

    /** Lets everything that is on hold be answered. */
    public function release(): void
    {
        touch("{$this->folder}/released");
    }

    /** @return list<array{method: string, version: string, path: string, query: array<string, string>, token: string, body: array<string, mixed>, message_id: string}> */
    public function requests(string $pathEnd = ''): array
    {
        $lines = array_filter(explode("\n", (string) @file_get_contents("{$this->folder}/requests")));
        $requests = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);

        return array_values(array_filter($requests, static fn (array $request): bool => str_ends_with($request['path'], $pathEnd)));
    }

    /** @return list<string> The text of every message we were asked to send, whatever the answer was. */
    public function texts(): array
    {
        return array_map(static fn (array $request): string => self::textOf($request['body']), $this->requests('/messages'));
    }

    /** @param  array<string, mixed>  $body  Of a message to Messenger or to WhatsApp. */
    public static function textOf(array $body): string
    {
        return $body['message']['text'] ?? $body['text']['body'] ?? $body['interactive']['body']['text'];
    }

    /** Waits for something that another process does. */
    public function waitForMessages(int $count): void
    {
        self::waitUntil(fn (): bool => count($this->requests('/messages')) >= $count);
    }

    public static function waitUntil(Closure $isDone): void
    {
        $deadline = microtime(true) + 20;
        while (! $isDone()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Waited 20 seconds in vain.');
            }
            usleep(5_000);
        }
    }

    private static function start(): self
    {
        $folder = storage_path('framework/testing/meta-'.getmypid().'-'.bin2hex(random_bytes(4)));
        mkdir($folder, 0777, true);
        $process = new Process([PHP_BINARY, __DIR__.'/fake-meta.php', $folder]);
        $process->setTimeout(null);
        $process->start();
        register_shutdown_function(static function () use ($process, $folder): void {
            $process->stop(0);
            array_map(unlink(...), glob("{$folder}/*") ?: []);
            @rmdir($folder);
        });
        self::waitUntil(static fn (): bool => is_file("{$folder}/port"));

        return new self($folder, $process, 'http://127.0.0.1:'.trim((string) file_get_contents("{$folder}/port")));
    }
}
