<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Messaging\Heartbeats;
use App\Console\Catalog\EraseImports;
use App\Console\Messaging\CheckMessaging;
use App\Console\Messaging\EraseMessageContent;
use App\Console\Messaging\SweepMessages;
use App\Infrastructure\Database\DatabaseVersionGuard;
use App\Infrastructure\Database\GuardSchemaCommands;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Loads the migrations and scheduled commands of one version (v1 or v2) and protects databases of the other. Routes: bootstrap/app.php. */
final class AppVersionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DatabaseVersionGuard::class, fn ($app): DatabaseVersionGuard => new DatabaseVersionGuard(
            $app->make('db'),
            (bool) config('app.legacy_v1'),
        ));
        // Shared, because it remembers when it last wrote.
        $this->app->singleton(Heartbeats::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(DatabaseVersionGuard::migrationPath((bool) config('app.legacy_v1')));

        Event::listen(CommandStarting::class, [GuardSchemaCommands::class, 'handle']);

        if (! config('app.legacy_v1')) {
            $this->commands([SweepMessages::class, EraseMessageContent::class, CheckMessaging::class, EraseImports::class]);
            Event::listen(JobPopping::class, fn (JobPopping $look) => $this->app->make(Heartbeats::class)->onLooking($look));
            Event::listen(ScheduledTaskFinished::class, fn (ScheduledTaskFinished $finished) => $this->app->make(Heartbeats::class)->onTaskFinished($finished));
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Two runs at once are safe, so a run that hangs must not keep the next ones from starting.
                $schedule->command('messages:sweep')->everyMinute();
                $schedule->command('messages:erase-content')->dailyAt('03:17');
                $schedule->command('catalog:erase-imports')->hourly();
            });
        }

        // Laravel sends no command events when APP_ENV=testing, which would switch the guard off there.
        if ($this->app->runningUnitTests()) {
            $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        }
    }
}
