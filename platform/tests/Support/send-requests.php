<?php

declare(strict_types=1);

/*
 * Runs one visitor's requests through the HTTP kernel in a process and database connection of its own.
 * Argument 1: JSON list of [method, uri, data, optional server values], argument 2: where to die, or empty. Output: JSON list of {status, body}. Used by RequestProcess.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tests\Support\DiesAt;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
// A point of DiesAt, or nothing.
($argv[2] ?? '') === '' || $app->booted(static fn () => DiesAt::point($app, $argv[2]));
$cookies = [];
$answers = [];

foreach (json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR) as $sent) {
    [$method, $uri, $data] = $sent;
    $request = Request::create($uri, $method, $data, $cookies, server: ($sent[3] ?? []) + ['HTTP_ACCEPT' => 'application/json']);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    foreach ($response->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie->getValue();
    }
    $answers[] = ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
    // The next request must find its user again from the session and the database.
    $app->make('auth')->forgetGuards();
}

echo json_encode($answers, JSON_THROW_ON_ERROR);
