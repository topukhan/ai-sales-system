<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Infrastructure\Database\DatabaseVersionGuard;
use App\Infrastructure\Database\GuardSchemaCommands;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

class WrongDatabaseGuardTest extends CommandLineTestCase
{
    private const REFUSED = 'Stopped before changing anything.';

    /** @return array<string, array{string, bool, string}> */
    public static function databaseModeAndCommand(): array
    {
        $cases = [];
        foreach (['empty', 'v1', 'v2'] as $contents) {
            foreach ([false, true] as $legacyMode) {
                foreach (GuardSchemaCommands::COMMANDS as $command) {
                    $cases[sprintf('%s database, %s mode, %s', $contents, $legacyMode ? 'v1' : 'v2', $command)] = [$contents, $legacyMode, $command];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('databaseModeAndCommand')]
    public function test_schema_command_runs_only_on_a_database_of_its_own_version(string $contents, bool $legacyMode, string $command): void
    {
        if ($contents !== 'empty') {
            $this->migrateAndSeed(legacyVersion: $contents === 'v1');
        }
        $before = $this->database->snapshot();

        $process = $this->database->artisan($legacyMode, [$command, '--force']);

        if ($contents !== 'empty' && ($contents === 'v1') !== $legacyMode) {
            $this->assertRefusedWithoutChange($process, $before);
            $this->assertCount(1, $before['users']['rows']);

            return;
        }

        $this->assertAllowed($process, $contents, $command, $legacyMode);
    }

    public function test_the_matrix_covers_every_command_that_changes_the_schema(): void
    {
        $this->assertSame(
            ['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'],
            GuardSchemaCommands::COMMANDS,
        );
    }

    public function test_message_names_the_found_tables_the_mode_and_the_fix(): void
    {
        $this->migrateAndSeed(legacyVersion: true);
        $message = $this->outputOf($this->database->artisan(false, ['migrate', '--force']));

        $this->assertStringContainsString("Database [{$this->database->name}] on connection [mysql] holds v1 tables: merchants, merchant_user, widgets, messenger_pages.", $message);
        $this->assertStringContainsString('The app runs in v2 mode (APP_LEGACY_V1=false).', $message);
        $this->assertStringContainsString('Fix: Set DB_DATABASE (or --database) to an empty or v2 database, or set APP_LEGACY_V1=true if you meant to run v1.', $message);
    }

    public function test_path_option_does_not_bypass_the_table_check(): void
    {
        $this->migrateAndSeed(legacyVersion: true);
        $before = $this->database->snapshot();

        foreach (['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback'] as $command) {
            $process = $this->database->artisan(false, [$command, '--path=database/migrations/platform', '--force']);
            $this->assertRefusedWithoutChange($process, $before);
        }
    }

    public function test_path_option_cannot_bring_in_the_other_versions_migrations(): void
    {
        $file = 'database/migrations/legacy/2026_12_25_000001_create_merchants_table.php';
        $cases = [
            [false, ['--path=database/migrations/legacy']],
            [false, ["--path={$file}"]],
            [false, ['--path=database/migrations/platform', '--path=database/migrations/platform/../legacy']],
            [false, ['--path=database/migrations/leg*']],
            [false, ['--realpath', '--path='.base_path('database/migrations/legacy')]],
            [true, ['--path=database/migrations/platform']],
        ];

        foreach ($cases as [$legacyMode, $options]) {
            $process = $this->database->artisan($legacyMode, ['migrate', '--force', ...$options]);
            $this->assertRefusedWithoutChange($process, []);
            $this->assertStringContainsString('Fix: remove --path', $this->outputOf($process));
        }
    }

    public function test_the_database_option_is_checked_instead_of_the_default_connection(): void
    {
        $this->migrateAndSeed(legacyVersion: true);
        $before = $this->database->snapshot();

        // The default connection is an empty in-memory database; only --database points at the v1 one.
        $process = $this->database->artisan(false, ['migrate:fresh', '--database=mysql', '--force'], [
            'DB_CONNECTION' => 'sqlite',
        ]);

        $this->assertRefusedWithoutChange($process, $before);
    }

    public function test_short_command_names_and_the_testing_environment_are_guarded_too(): void
    {
        $this->migrateAndSeed(legacyVersion: true);
        $before = $this->database->snapshot();

        $this->assertRefusedWithoutChange($this->database->artisan(false, ['migrate:fre', '--force']), $before);
        $this->assertRefusedWithoutChange($this->database->artisan(false, ['migrate:fresh', '--force'], ['APP_ENV' => 'testing']), $before);
        $this->assertRefusedWithoutChange($this->database->artisan(false, ['migrate:fresh', '--force'], ['APP_ENV' => 'production']), $before);
    }

    public function test_a_database_holding_tables_of_both_versions_is_refused_in_both_modes(): void
    {
        $this->migrateAndSeed(legacyVersion: true);
        $this->database->execute('CREATE TABLE tenants (id INT PRIMARY KEY)');
        $before = $this->database->snapshot();

        foreach ([false, true] as $legacyMode) {
            $process = $this->database->artisan($legacyMode, ['migrate:fresh', '--force']);
            $this->assertRefusedWithoutChange($process, $before);
            $this->assertStringContainsString('holds tables of both versions', $this->outputOf($process));
        }
    }

    public function test_a_database_with_only_shared_tables_is_allowed_in_both_modes(): void
    {
        foreach ([false, true] as $legacyMode) {
            $this->assertSucceeded($this->database->artisan($legacyMode, ['migrate:fresh', '--path=database/migrations', '--force']));
            $this->assertSame(self::SHARED_TABLES, $this->database->tables());

            $this->assertSucceeded($this->database->artisan($legacyMode, ['migrate', '--force']));
            $this->assertSame($this->expectedTables($legacyMode), $this->database->tables());
            $this->assertSucceeded($this->database->artisan($legacyMode, ['db:wipe', '--force']));
        }
    }

    public function test_a_database_that_does_not_exist_yet_is_allowed(): void
    {
        $this->database->drop();
        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));
        $this->database->execute("USE `{$this->database->name}`");
        $this->assertSame($this->expectedTables(legacyMode: false), $this->database->tables());
    }

    public function test_a_database_that_cannot_be_checked_is_not_treated_as_empty(): void
    {
        config(['database.connections.unreachable' => ['port' => '1'] + config('database.connections.mysql')]);

        $this->expectException(QueryException::class);
        $this->app->make(DatabaseVersionGuard::class)->assertDatabaseMatchesMode('unreachable');
    }

    /** @param  array<string, mixed>  $before */
    private function assertRefusedWithoutChange(Process $process, array $before): void
    {
        $this->assertStringContainsString(self::REFUSED, $this->outputOf($process), "Not refused: {$process->getCommandLine()}");
        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame($before, $this->database->snapshot());
    }

    private function assertAllowed(Process $process, string $contents, string $command, bool $legacyMode): void
    {
        $output = $this->outputOf($process);
        $this->assertStringNotContainsString(self::REFUSED, $output);

        // Laravel itself fails to roll back a database that was never migrated. The guard is not involved.
        if ($contents === 'empty' && $command === 'migrate:rollback') {
            $this->assertStringContainsString("migrations' doesn't exist", $output);
            $this->assertSame([], $this->database->tables());

            return;
        }

        // Known v1 defect: its messenger migration cannot be rolled back on MySQL. The command did get past the guard.
        if ($contents === 'v1' && in_array($command, ['migrate:refresh', 'migrate:reset', 'migrate:rollback'], true)) {
            $this->assertMatchesRegularExpression('/add_order_link_to_messages .* DONE/', $output);
            $this->assertStringContainsString('messages_channel_mid_unique', $output);

            return;
        }

        $this->assertSucceeded($process);
        $this->assertSame($this->tablesAfter($command, $legacyMode, wasEmpty: $contents === 'empty'), $this->database->tables());
    }

    /** @return list<string> */
    private function tablesAfter(string $command, bool $legacyMode, bool $wasEmpty): array
    {
        return match ($command) {
            'migrate', 'migrate:fresh', 'migrate:refresh' => $this->expectedTables($legacyMode),
            'migrate:reset', 'migrate:rollback' => $wasEmpty ? [] : ['migrations'],
            'db:wipe' => [],
        };
    }
}
