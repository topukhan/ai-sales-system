<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Names describe what a thing is, not the project step it was built in. */
class NeutralNamesTest extends CommandLineTestCase
{
    /**
     * The letter M (any case) or a capital R with a number after it, at the start of a word or inside a
     * camelCase one; or the word itself. This file is searched too, so its samples are put together below.
     */
    private const PATTERN = '/(?<![A-Za-z0-9])(?:[Mm]\d{1,2}(?!\d)|R\d(?!\d))|[a-z][MR]\d(?!\d)|(?i:mile[s]tone)/';

    private const DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'resources', 'routes', 'tests', '../.github/workflows'];

    private const FILES = [
        'phpunit.xml', 'phpunit.platform.xml', '.env.example', 'composer.json', 'package.json', 'vite.config.js', 'README.md',
    ];

    public function test_no_file_name_or_content_uses_a_project_step_name(): void
    {
        $found = [];
        $files = $this->files();
        foreach ($files as $path) {
            foreach ([$path, ...explode("\n", (string) file_get_contents(base_path($path)))] as $line => $text) {
                if ($this->hasStepName($text, isTest: str_starts_with($path, 'tests/'))) {
                    $found[] = "{$path}:{$line}: ".trim(mb_strimwidth($text, 0, 160));
                }
            }
        }

        $this->assertGreaterThan(200, count($files));
        $this->assertSame([], $found);
    }

    public function test_no_route_table_column_or_permission_uses_a_project_step_name(): void
    {
        $names = array_keys(Gate::abilities());
        $this->assertContains('membership.manage_team', $names);

        foreach ([false, true] as $legacyMode) {
            $routes = $this->database->artisan($legacyMode, ['route:list', '--json']);
            $this->assertSucceeded($routes);
            foreach (json_decode($routes->getOutput(), true, flags: JSON_THROW_ON_ERROR) as $route) {
                array_push($names, $route['uri'], (string) $route['name'], $route['action'], ...$route['middleware']);
            }

            $this->assertSucceeded($this->database->artisan($legacyMode, ['migrate', '--force']));
            foreach ($this->database->tables() as $table) {
                array_push($names, $table, ...array_column($this->database->select("SHOW COLUMNS FROM `{$table}`"), 'Field'));
            }
            array_push($names, ...array_column($this->database->select('SELECT migration FROM migrations'), 'migration'));
            $this->assertSucceeded($this->database->artisan($legacyMode, ['db:wipe', '--force']));
        }

        $this->assertContains('tenants', $names);
        $this->assertContains('merchants', $names);
        $this->assertSame([], array_values(array_filter($names, fn (string $name): bool => $this->hasStepName($name, isTest: false))));
    }

    /** @return array<string, array{string, bool}> */
    public static function samples(): array
    {
        $m = 'M'.'2';

        return [
            'class' => ["{$m}Policy", true],
            'namespace' => ["App\\Http\\{$m}\\Thing", true],
            'route' => ['/'.strtolower($m).'/shops', true],
            'route prefix' => ["prefix('".strtolower($m)."')", true],
            'session key' => [strtolower($m).'_tenant_id', true],
            'method' => ["test_all_{$m}_tables", true],
            'camel case' => ["seed{$m}Tenant", true],
            'comment' => ["// Default {$m}.5 seam", true],
            'roadmap node' => ['// Added in R'.'1', true],
            'the word' => ['// next Mile'.'stone', true],
            'local variable for a second message' => ['$'.strtolower($m).'->id', false],
            'icon path' => ['<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5"/>', false],
            'storage product' => ['Cloudflare R'.'2', false],
        ];
    }

    #[DataProvider('samples')]
    public function test_the_search_recognises_project_step_names_and_nothing_else(string $text, bool $expected): void
    {
        $this->assertSame($expected, $this->hasStepName($text, isTest: false));
    }

    private function hasStepName(string $text, bool $isTest): bool
    {
        // Not names: icon drawings, one-letter variables, and a cloud product.
        $text = (string) preg_replace(['/\bd="[^"]*"/', '/\$[mr]\d+\b/', '/Cloudflare R2/'], '', $text);
        if ($isTest) {
            // Sample message IDs such as 'm1'.
            $text = (string) preg_replace('/([\'"])m\d+\1/', '', $text);
        }

        return preg_match(self::PATTERN, $text) === 1;
    }

    /** @return list<string> Paths relative to the application. */
    private function files(): array
    {
        $files = self::FILES;
        foreach (self::DIRECTORIES as $directory) {
            $visible = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator(base_path($directory), RecursiveDirectoryIterator::SKIP_DOTS),
                fn (SplFileInfo $entry): bool => $entry->getPathname() !== base_path('bootstrap/cache'),
            );
            foreach (new RecursiveIteratorIterator($visible) as $file) {
                $files[] = $directory.substr($file->getPathname(), strlen(base_path($directory)));
            }
        }

        return $files;
    }
}
