<?php

declare(strict_types=1);

namespace App\Providers;

use App\Infrastructure\Database\DatabaseVersionGuard;
use App\Infrastructure\Database\GuardSchemaCommands;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Loads the migrations of one version (v1 or v2) and protects databases of the other. Routes: bootstrap/app.php. */
final class AppVersionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DatabaseVersionGuard::class, fn ($app): DatabaseVersionGuard => new DatabaseVersionGuard(
            $app->make('db'),
            (bool) config('app.legacy_v1'),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(DatabaseVersionGuard::migrationPath((bool) config('app.legacy_v1')));

        Event::listen(CommandStarting::class, [GuardSchemaCommands::class, 'handle']);

        // Laravel sends no command events when APP_ENV=testing, which would switch the guard off there.
        if ($this->app->runningUnitTests()) {
            $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        }
    }
}
