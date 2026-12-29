<?php

declare(strict_types=1);

namespace Tests\Evaluation;

/** One JSON line for each case and run, written at once. A later line about the same case and run replaces the earlier. */
final class ResultsFile
{
    public function __construct(public readonly string $path) {}

    /** Results of the same model, prompt and cases share a file. Anything else gets another one. */
    public static function in(string $folder, string $model, string $promptVersion): self
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', "results-{$model}-{$promptVersion}-".Cases::hash());

        return new self("{$folder}/{$name}.jsonl");
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  string  $secret  The key. Should it be anywhere in the result, it is not written.
     */
    public function add(array $result, string $secret = ''): void
    {
        // Attempts that failed in an earlier start of the harness stay counted.
        $before = $this->read()[($result['case'] ?? '').'#'.($result['run'] ?? '')] ?? null;
        $failed = ($before['status'] ?? '') === 'provider_failure' ? [...$before['earlier_failures'] ?? [], $before['failure']] : [];
        $result['earlier_failures'] = [...$failed, ...$result['earlier_failures'] ?? []];
        $result['attempts'] = count($result['earlier_failures']) + 1;
        $line = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $line = $secret === '' ? $line : str_replace($secret, '[key]', $line);
        // A run that was killed while writing may have left half a line.
        $before = is_file($this->path) && filesize($this->path) > 0 && ! str_ends_with((string) file_get_contents($this->path), "\n") ? "\n" : '';
        file_put_contents($this->path, "{$before}{$line}\n", FILE_APPEND | LOCK_EX);
    }

    /** @return array<string, array<string, mixed>> By "case#run", the newest of each. */
    public function read(): array
    {
        $results = [];
        foreach (is_file($this->path) ? file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $result = json_decode($line, true);
            if (is_array($result)) {
                $results["{$result['case']}#{$result['run']}"] = $result;
            }
        }

        return $results;
    }

    /** @return array<string, true> "case#run" that need not run again. A failure of the provider is tried again. */
    public function done(): array
    {
        return array_map(static fn (): bool => true, array_filter($this->read(), static fn (array $r): bool => $r['status'] === 'judged'));
    }
}
