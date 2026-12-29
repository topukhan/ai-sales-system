<?php

declare(strict_types=1);

namespace Tests\Evaluation;

/** What the environment says about a run. The key is read here and in no other place. */
final class Settings
{
    public static function value(string $name, string $default = ''): string
    {
        $value = getenv($name);

        return $value === false || trim($value) === '' ? $default : trim($value);
    }

    public static function key(): string
    {
        return self::value('EVALUATION_GEMINI_KEY');
    }

    public static function model(): string
    {
        return self::value('EVALUATION_MODEL', (require __DIR__.'/../../config/assistant.php')['providers']['gemini']['model']);
    }

    /** @return array{key: string, model: string, pause: int, limit_retries: int, limit_wait: int} */
    public static function options(): array
    {
        return [
            'key' => self::key(), 'model' => self::model(),
            'pause' => (int) self::value('EVALUATION_PAUSE_SECONDS', '10'),
            'limit_retries' => (int) self::value('EVALUATION_LIMIT_RETRIES', '3'),
            'limit_wait' => (int) self::value('EVALUATION_LIMIT_WAIT_SECONDS', '65'),
        ];
    }

    /**
     * The settings of a run that are written with its results. The key is not one of them.
     *
     * @param  array{pause: int, limit_retries: int, limit_wait: int}  $options
     * @return array<string, int|string>
     */
    public static function recorded(array $options): array
    {
        return [
            'pause_seconds' => $options['pause'], 'limit_retries' => $options['limit_retries'],
            'limit_wait_seconds' => $options['limit_wait'], 'runs' => max(1, (int) self::value('EVALUATION_RUNS', '1')),
            'cases' => self::value('EVALUATION_CASES', 'all'), 'situations' => self::value('EVALUATION_SITUATIONS', 'all'),
            'languages' => self::value('EVALUATION_LANGUAGES', 'all'),
        ];
    }

    public static function output(): string
    {
        return rtrim(self::value('EVALUATION_OUTPUT', self::value('HOME', sys_get_temp_dir()).'/ai-sales-evaluation'), '/');
    }

    /** @return ?string Why this folder cannot take the results: they must not get into the public repository. */
    public static function prepareOutput(string $folder): ?string
    {
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true)) {
            return "The folder {$folder} cannot be made.";
        }
        $repository = (string) realpath(__DIR__.'/../../..');

        return str_starts_with(realpath($folder).'/', "{$repository}/") ? 'EVALUATION_OUTPUT must be outside the repository.' : null;
    }

    public static function commit(): string
    {
        $git = 'git -C '.escapeshellarg(__DIR__);
        $commit = trim((string) shell_exec("{$git} rev-parse --short HEAD 2>/dev/null"));
        $isChanged = trim((string) shell_exec("{$git} status --porcelain 2>/dev/null")) !== '';

        return $commit === '' ? 'unknown' : $commit.($isChanged ? ' with uncommitted changes' : '');
    }

    /**
     * The cases that EVALUATION_CASES, EVALUATION_SITUATIONS and EVALUATION_LANGUAGES leave (comma separated), each
     * EVALUATION_RUNS times.
     *
     * @return array<string, array{array<string, mixed>, int}> By "case#run".
     */
    public static function selection(): array
    {
        $wanted = static fn (string $name): array => array_values(array_filter(array_map(trim(...), explode(',', self::value($name)))));
        $filters = ['id' => $wanted('EVALUATION_CASES'), 'situation' => $wanted('EVALUATION_SITUATIONS'), 'language' => $wanted('EVALUATION_LANGUAGES')];
        $selection = [];
        foreach (range(1, max(1, (int) self::value('EVALUATION_RUNS', '1'))) as $run) {
            foreach (Cases::all() as $id => $case) {
                if (array_filter($filters, static fn (array $only, string $field): bool => $only !== [] && ! in_array($case[$field], $only, true), ARRAY_FILTER_USE_BOTH) === []) {
                    $selection["{$id}#{$run}"] = [$case, $run];
                }
            }
        }

        return $selection;
    }
}
