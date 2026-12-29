<?php

declare(strict_types=1);

/*
 * One task of the application in a process of its own. Used by AppProcess.
 * Argument 1: JSON of {webhook: {body, secret}} or {artisan: [arguments]}, and die_at: a point of DiesAt, or null.
 * Output: JSON of {status, body}.
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\DiesAt;

require __DIR__.'/../../vendor/autoload.php';

$task = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$app = require __DIR__.'/../../bootstrap/app.php';
$app->booted(static function () use ($app, $task): void {
    Http::preventStrayRequests()->allowStrayRequests(['http://127.0.0.1:*']);
    $task['die_at'] === null || DiesAt::point($app, $task['die_at']);
});

if (isset($task['webhook'])) {
    $body = $task['webhook']['body'];
    $request = Request::create('/webhooks/messenger', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $task['webhook']['secret']),
    ], content: $body);
    $response = $app->make(HttpKernel::class)->handle($request);
    $answer = ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
} else {
    $output = new BufferedOutput;
    $status = $app->make(ConsoleKernel::class)->handle(new ArgvInput(['artisan', ...$task['artisan']]), $output);
    $answer = ['status' => $status, 'body' => $output->fetch()];
}

echo json_encode($answer, JSON_THROW_ON_ERROR);
