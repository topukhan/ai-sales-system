<?php

declare(strict_types=1);

/*
 * The language cases against a real model, by hand, never in CI. It needs a MySQL or MariaDB server and costs
 * requests of the key. From platform/:
 *
 *   AI_EVALUATION=1 EVALUATION_GEMINI_KEY=... vendor/bin/phpunit -c phpunit.evaluation.xml
 *   php tests/Evaluation/summary.php <results file>
 *
 * Optional: EVALUATION_MODEL, EVALUATION_OUTPUT (a folder outside the repository), EVALUATION_CASES,
 * EVALUATION_SITUATIONS, EVALUATION_LANGUAGES, EVALUATION_RUNS, EVALUATION_PAUSE_SECONDS, EVALUATION_LIMIT_RETRIES,
 * EVALUATION_LIMIT_WAIT_SECONDS, EVALUATION_DATABASE (with "eval" or "evaluation" as a word of its name; it is emptied), DB_HOST, DB_PORT,
 * DB_USERNAME, DB_PASSWORD.
 */

use Tests\Evaluation\Isolation;
use Tests\Evaluation\Settings;

require __DIR__.'/../../vendor/autoload.php';

$refuse = static function (string $why): never {
    fwrite(STDERR, "\nThe evaluation does not start: {$why}\n");
    exit(1);
};

if (getenv('AI_EVALUATION') !== '1') {
    $refuse('set AI_EVALUATION=1. It sends requests to the real Gemini.');
}
if (Settings::key() === '') {
    $refuse('set EVALUATION_GEMINI_KEY.');
}
$problem = Settings::prepareOutput(Settings::output());
if ($problem !== null) {
    $refuse($problem);
}
$database = Settings::value('EVALUATION_DATABASE', 'ai_sales_evaluation');
if (! Isolation::isEvaluationDatabase($database)) {
    $refuse('EVALUATION_DATABASE is emptied, so "eval" or "evaluation" must be a word of its name, between underscores.');
}
$cached = Isolation::cachedConfig(dirname(__DIR__, 2));
if ($cached !== null) {
    $refuse("there is a cached config, {$cached}, which would choose the database. Run php artisan config:clear.");
}

// Set here, and the application reads no .env file (see EvaluationTest), so nothing of a developer's setup is used.
$environment = Isolation::environment($database);
foreach ($environment as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

try {
    (new PDO("mysql:host={$environment['DB_HOST']};port={$environment['DB_PORT']}", $environment['DB_USERNAME'], $environment['DB_PASSWORD']))
        ->exec("CREATE DATABASE IF NOT EXISTS `{$database}`");
} catch (PDOException) {
    $refuse("no database server at {$environment['DB_HOST']}:{$environment['DB_PORT']}, or it refused to make {$database}.");
}
