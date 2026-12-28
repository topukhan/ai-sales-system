<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Illuminate\Console\Events\CommandStarting;
use Symfony\Component\Console\Input\InputInterface;

/** Runs the version check before any command that changes the schema. Throwing here means the command never starts. */
final class GuardSchemaCommands
{
    /** @var list<string> */
    public const COMMANDS = ['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'];

    public function __construct(private readonly DatabaseVersionGuard $guard) {}

    /** @throws WrongDatabaseException */
    public function handle(CommandStarting $event): void
    {
        if (! in_array($event->command, self::COMMANDS, true)) {
            return;
        }

        $this->guard->assertPathsMatchMode($this->paths($event->input));
        $this->guard->assertDatabaseMatchesMode($this->option($event->input, 'database') ?: null);
    }

    /** @return list<string> */
    private function paths(InputInterface $input): array
    {
        $paths = array_values(array_map(strval(...), (array) $this->option($input, 'path')));

        return $this->option($input, 'realpath')
            ? $paths
            : array_map(static fn (string $path): string => base_path($path), $paths);
    }

    private function option(InputInterface $input, string $name): mixed
    {
        return $input->hasOption($name) ? $input->getOption($name) : null;
    }
}
