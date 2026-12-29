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
 * EVALUATION_LIMIT_WAIT_SECONDS, EVALUATION_DATABASE (its name must hold "eval"; it is emptied), DB_HOST, DB_PORT,
 * DB_USERNAME, DB_PASSWORD.
 */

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
if (preg_match('/^\w*eval\w*$/', $database) !== 1) {
    $refuse('EVALUATION_DATABASE is emptied, so its name must hold "eval".');
}

// Set here and not taken from a .env file, so that nothing of a developer's setup is used or emptied.
$environment = [
    'APP_ENV' => 'testing', 'APP_LEGACY_V1' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_DATABASE' => $database,
    'DB_HOST' => Settings::value('DB_HOST', '127.0.0.1'), 'DB_PORT' => Settings::value('DB_PORT', '3306'),
    'DB_USERNAME' => Settings::value('DB_USERNAME', 'root'), 'DB_PASSWORD' => Settings::value('DB_PASSWORD', 'root'),
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    'LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'error', 'BCRYPT_ROUNDS' => '4',
    // Nothing listens there: Meta is never reached. Gemini is the real one.
    'META_GRAPH_TEST_URL' => 'http://127.0.0.1:1', 'META_APP_ID' => '', 'GEMINI_TEST_URL' => '',
];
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
