<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Application\Ai\Prompt\SalesPrompt;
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

        if (self::stopsTheRun($result)) {
            self::$stopped = "Stopped at {$case['id']}: {$result['failure']}.";
            $this->markTestSkipped(self::$stopped);
        }
        self::file()->add(['run' => $run, 'model' => $options['model'], 'commit' => Settings::commit(), 'cases' => Cases::hash(), 'date' => date('c')] + $result, $options['key']);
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
