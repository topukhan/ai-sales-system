<?php

declare(strict_types=1);

use Tests\Support\FakeMeta;

/*
 * A small HTTP server that behaves like the parts of Meta we use, and writes down every request. Used by FakeMeta.
 * Argument 1: its folder. It writes `port` and `requests`, and reads `pages`, `plan` and `released`.
 *
 * plan: what happens to the next requests for sending, one entry each: {do: accept|refuse|hang|close|slow|hold, ...}.
 * hold and a refusal with `hold` are answered once the file `released` exists.
 * It takes the message unless `do` is refuse. Without a plan it accepts.
 */

require __DIR__.'/../../vendor/autoload.php';

$folder = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents("{$folder}/port.new", substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1));
rename("{$folder}/port.new", "{$folder}/port");

$read = static fn (string $name): array => json_decode((string) @file_get_contents("{$folder}/{$name}"), true) ?? [];
/** @var array<int, array{socket: resource, data: string, answer: ?string, at: float, hold: bool, dead: bool}> $clients */
$clients = [];
$parent = posix_getppid();

$respond = static fn (int $status, array|string $body): string => "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: "
    .strlen(is_array($body) ? json_encode($body) : $body)."\r\n\r\n".(is_array($body) ? json_encode($body) : $body);
$error = static fn (int $status, int $code, ?int $subcode = null, string $text = 'Refused'): string => $respond($status, [
    'error' => array_filter(['message' => $text, 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $subcode]),
]);

$answer = static function (array $request) use ($folder, $read, $respond, $error): array {
    $pages = $read('pages');
    $page = $pages[$request['token']] ?? null;
    if ($request['path'] === 'debug_token') {
        $asked = $pages[$request['query']['input_token'] ?? ''] ?? null;
        if (isset($asked['secret']) && $request['token'] !== "{$asked['app_id']}|{$asked['secret']}") {
            return ['answer' => $error(400, 101)];
        }

        return ['answer' => $respond(200, ['data' => $asked === null || $asked['is_expired'] ? ['is_valid' => false] : array_filter([
            'is_valid' => true, 'type' => $asked['type'], 'app_id' => $asked['app_id'], 'profile_id' => $asked['page'], 'scopes' => $asked['scopes'],
        ])])];
    }
    if ($page === null || $page['is_expired']) {
        return ['answer' => $error(400, 190, 463, "The token {$request['token']} has expired.")];
    }
    if (isset($page['secret']) && ($request['query']['appsecret_proof'] ?? '') !== hash_hmac('sha256', $request['token'], $page['secret'])) {
        return ['answer' => $error(400, 100, null, 'Invalid appsecret_proof')];
    }
    $isNumber = isset($page['account']) && in_array(strstr($request['path'], '/messages', true), $page['numbers'], true);
    if (isset($page['account']) && ! $isNumber) {
        if ($request['path'] === "{$page['account']}/subscribed_apps") {
            return ['answer' => $page['can_subscribe'] ? $respond(200, ['success' => true]) : $error(403, 200)];
        }
        if ($request['path'] !== "{$page['account']}/phone_numbers") {
            return ['answer' => $error(400, 100, 33)];
        }
        $from = (int) ($request['query']['after'] ?? 0);
        $to = $from + $page['per_page'];
        $numbers = array_map(static fn (string $id): array => ['id' => $id], array_slice($page['numbers'], $from, $page['per_page']));

        return ['answer' => $respond(200, ['data' => $numbers] + ($to < count($page['numbers']) ? ['paging' => ['cursors' => ['after' => (string) $to], 'next' => 'more']] : []))];
    }
    if (! $isNumber && $request['path'] === 'me') {
        return ['answer' => $respond(200, ['id' => $page['page']])];
    }
    if (! $isNumber && $request['path'] !== "{$page['page']}/messages" && $request['path'] !== "{$page['page']}/subscribed_apps") {
        return ['answer' => $error(400, 100, 33)];
    }
    if (str_ends_with($request['path'], '/subscribed_apps')) {
        return ['answer' => $page['can_subscribe'] ? $respond(200, ['success' => true]) : $error(403, 200)];
    }

    $plan = $read('plan');
    $step = array_shift($plan) ?? ['do' => 'accept'];
    file_put_contents("{$folder}/plan", json_encode($plan));
    $accepted = $respond(200, $isNumber
        ? ['messaging_product' => 'whatsapp', 'messages' => [['id' => $request['message_id']]]]
        : ['recipient_id' => $request['body']['recipient']['id'], 'message_id' => $request['message_id']]);

    return match ($step['do']) {
        'accept' => ['answer' => $accepted],
        'slow' => ['answer' => $accepted, 'at' => microtime(true) + $step['seconds']],
        'hold' => ['answer' => $accepted, 'hold' => true],
        'hang' => [],
        'close' => ['dead' => true],
        'refuse' => ['answer' => $error($step['status'], $step['code'], $step['subcode'], 'Refused: '.FakeMeta::textOf($request['body'])), 'hold' => $step['hold'] ?? false],
        'say' => ['answer' => $respond($step['status'], $step['body'])],
    };
};

$sent = 0;
while (posix_getppid() === $parent) {
    clearstatcache();
    $sockets = [$server, ...array_column($clients, 'socket')];
    $write = $except = null;
    @stream_select($sockets, $write, $except, 0, 5_000);

    if (in_array($server, $sockets, true) && ($socket = @stream_socket_accept($server, 0)) !== false) {
        stream_set_blocking($socket, false);
        $clients[(int) $socket] = ['socket' => $socket, 'data' => '', 'answer' => null, 'at' => 0.0, 'hold' => false, 'dead' => false, 'done' => false];
    }
    foreach ($clients as $id => $client) {
        $client['data'] .= (string) fread($client['socket'], 65536);
        [$head, $body] = explode("\r\n\r\n", $client['data'], 2) + [1 => ''];
        $length = preg_match('/^content-length: *(\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;

        if (! $client['done'] && str_contains($client['data'], "\r\n\r\n") && strlen($body) >= $length) {
            [$method, $target] = explode(' ', $head);
            preg_match('/^authorization: *Bearer *(\S+)/mi', $head, $token);
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            $path = explode('/', ltrim((string) parse_url($target, PHP_URL_PATH), '/'), 2);
            $request = [
                'method' => $method, 'version' => $path[0], 'path' => $path[1] ?? '', 'query' => $query, 'token' => $token[1] ?? '',
                'body' => json_decode($body, true) ?? [], 'message_id' => 'm_sent_'.getmypid().'_'.(++$sent),
            ];
            $client = [...$client, 'done' => true, ...$answer($request)];
            // Written last, so that who sees the request also sees what became of it.
            file_put_contents("{$folder}/requests", json_encode($request)."\n", FILE_APPEND);
        }
        if ($client['dead'] || feof($client['socket'])) {
            fclose($client['socket']);
            unset($clients[$id]);

            continue;
        }
        if ($client['answer'] !== null && microtime(true) >= $client['at'] && (! $client['hold'] || is_file("{$folder}/released"))) {
            @fwrite($client['socket'], $client['answer']);
            fclose($client['socket']);
            unset($clients[$id]);

            continue;
        }
        $clients[$id] = $client;
    }
}
