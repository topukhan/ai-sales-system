<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Application\Ai\Prompt\SalesPrompt;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Platform\PlatformTestCase;

/**
 * The language cases against the REAL model. Run by hand only: phpunit -c phpunit.evaluation.xml.
 * Meta stays a server on this computer.
 */
class EvaluationTest extends PlatformTestCase
{
    use RunsCases;

    private static ?string $stopped = null;

    private static int $ran = 0;

    /** As the parent does it, but with no .env file, and refusing any other database than the evaluation's. */
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        // No .env lies in this folder.
        $app->useEnvironmentPath(__DIR__);
        $this->traitsUsedByTest = array_flip(class_uses_recursive(static::class));
        $app->make(Kernel::class)->bootstrap();
        $config = $app->make('config');
        Isolation::verify((string) $config->get('database.default'), (array) $config->get('database.connections.mysql'), (string) getenv('DB_DATABASE'));

        return $app;
    }

    /** @return iterable<string, array{?array<string, mixed>, int}> What is still to do. */
    public static function pending(): iterable
    {
        $file = self::file();
        $selected = Settings::selection();
        $pending = array_diff_key($selected, $file->done());
        $requests = array_sum(array_map(static fn (array $p): int => Cases::expectedRequests($p[0]), $pending));
        $most = 6 * array_sum(array_map(static fn (array $p): int => count($p[0]['messages']), $pending));
        fwrite(STDERR, sprintf(
            "\nModel %s, prompt %s. %d of %d case runs to do. About %d model requests (at most %d).\nResults: %s\n\n",
            Settings::model(), SalesPrompt::VERSION, count($pending), count($selected), $requests, $most, $file->path,
        ));

        return $pending ?: ['nothing left to do' => [null, 0]];
    }

    /** @param  ?array<string, mixed>  $case */
    #[DataProvider('pending')]
    public function test_case(?array $case, int $run): void
    {
        if ($case === null || self::$stopped !== null) {
            $this->markTestSkipped(self::$stopped ?? 'Every selected case has a result already.');
        }
        // The one address besides this computer that may be reached.
        Http::allowStrayRequests(['http://127.0.0.1:*', 'https://generativelanguage.googleapis.com/*']);
        $options = Settings::options();
        if (self::$ran++ > 0) {
            sleep($options['pause']);
        }

        $result = $this->runCase($case, $options);

        // Written also when it stops the run, so that the attempt is counted later.
        self::file()->add([
            'run' => $run, 'model' => $options['model'], 'commit' => Settings::commit(), 'cases' => Cases::hash(),
            'date' => date('c'), 'settings' => Settings::recorded($options),
        ] + $result, $options['key']);
        if (self::stopsTheRun($result)) {
            self::$stopped = "Stopped at {$case['id']}: {$result['failure']}.";
            $this->markTestSkipped(self::$stopped);
        }
        $this->addToAssertionCount(1);
    }

    public static function tearDownAfterClass(): void
    {
        $file = self::file();
        if (self::$stopped !== null) {
            fwrite(STDERR, "\n\n".self::$stopped." Nothing is lost: run the same command again to continue.\n");
        }
        fwrite(STDERR, "\nSummary: php tests/Evaluation/summary.php {$file->path}\n");
        parent::tearDownAfterClass();
    }

    private static function file(): ResultsFile
    {
        return ResultsFile::in(Settings::output(), Settings::model(), SalesPrompt::VERSION);
    }
}
