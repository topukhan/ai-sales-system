<?php

declare(strict_types=1);

/*
 * A small HTTP server that behaves like Gemini's generateContent with function calling. Used by FakeGemini.
 * Argument 1: its folder. It writes `port`, `requests` and `issued`, and reads `plan`.
 *
 * plan: what happens to the next requests, one entry each: {do: reply|call|text|status|raw|hang|close|redirect, ...},
 * with `repeat` the entry stays. Like Gemini 3 it refuses (400) a history of calls that does not come back unchanged,
 * with its thought signature on the first call, followed by one response for each call. Without a plan it replies.
 */

$folder = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents("{$folder}/port.new", substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1));
rename("{$folder}/port.new", "{$folder}/port");

/** @var array<int, array{socket: resource, data: string, done: bool}> $clients */
$clients = [];
$issued = 0;
$parent = posix_getppid();

$respond = static function (int $status, string $body, string $headers = ''): string {
    return "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\nConnection: close\r\n{$headers}Content-Length: ".strlen($body)."\r\n\r\n{$body}";
};
$candidate = static fn (array $parts): string => (string) json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => $parts], 'finishReason' => 'STOP']]]);

/** @return ?string What is wrong with the calls that came back. */
$wrongHistory = static function (stdClass $body) use ($folder): ?string {
    $given = array_filter(explode("\n", (string) @file_get_contents("{$folder}/issued")));
    foreach ($body->contents as $at => $content) {
        $calls = array_values(array_filter($content->parts, static fn (stdClass $part): bool => isset($part->functionCall)));
        if ($calls === []) {
            continue;
        }
        if (! in_array(json_encode($content->parts), $given, true)) {
            return 'The calls or their thought signature did not come back unchanged.';
        }
        $results = $body->contents[$at + 1]->parts ?? [];
        foreach ($calls as $number => $call) {
            $result = $results[$number]->functionResponse ?? null;
            if ($result === null || $result->id !== $call->functionCall->id || $result->name !== $call->functionCall->name || ! is_object($result->response)) {
                return 'A call has no response of its own.';
            }
        }
    }

    return null;
};

$answer = static function (stdClass $body) use ($folder, &$issued, $respond, $candidate): ?string {
    $plan = json_decode((string) @file_get_contents("{$folder}/plan")) ?: [];
    $step = $plan[0] ?? (object) ['do' => 'reply', 'text' => 'Hello from the fake.'];
    if (! ($step->repeat ?? false)) {
        array_shift($plan);
        file_put_contents("{$folder}/plan", json_encode($plan));
    }
    $allowed = $body->toolConfig->functionCallingConfig->allowedFunctionNames ?? null;
    $steps = $step->do === 'reply' ? (object) ['do' => 'call', 'calls' => [(object) ['name' => 'reply', 'args' => (object) ['topic' => $step->topic ?? 'other', 'text' => $step->text]]]] : $step;
    if ($steps->do === 'call') {
        $parts = [];
        foreach ($steps->calls as $number => $call) {
            $part = ['functionCall' => ['name' => $call->name, 'args' => (object) $call->args, 'id' => 'call_'.++$issued]];
            if ($number === 0) {
                $part['thoughtSignature'] = 'signature_'.$issued.'+/=';
            }
            $parts[] = $part;
        }
        file_put_contents("{$folder}/issued", json_encode(json_decode((string) json_encode($parts)))."\n", FILE_APPEND);

        return $respond(200, $candidate($parts));
    }

    return match ($step->do) {
        'text' => $respond(200, $candidate([['text' => $step->text]])),
        'status' => $respond($step->status, (string) json_encode($step->body ?? ['error' => ['code' => $step->status, 'message' => 'Secret words of the provider']])),
        'raw' => $respond(200, $step->body),
        'redirect' => $respond(307, '{}', "Location: {$step->to}\r\n"),
        'close' => '',
        'hang' => null,
    };
};

while (posix_getppid() === $parent) {
    $sockets = [$server, ...array_column($clients, 'socket')];
    $write = $except = null;
    @stream_select($sockets, $write, $except, 0, 5_000);

    if (in_array($server, $sockets, true) && ($socket = @stream_socket_accept($server, 0)) !== false) {
        stream_set_blocking($socket, false);
        $clients[(int) $socket] = ['socket' => $socket, 'data' => '', 'done' => false];
    }
    foreach ($clients as $id => $client) {
        $client['data'] .= (string) fread($client['socket'], 65536);
        [$head, $body] = explode("\r\n\r\n", $client['data'], 2) + [1 => ''];
        $length = preg_match('/^content-length: *(\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;

        if (! $client['done'] && str_contains($client['data'], "\r\n\r\n") && strlen($body) >= $length) {
            $client['done'] = true;
            [$method, $target] = explode(' ', $head);
            preg_match('/^x-goog-api-key: *(\S+)/mi', $head, $key);
            $request = json_decode($body);
            $wrong = $request instanceof stdClass ? $wrongHistory($request) : 'No JSON.';
            file_put_contents("{$folder}/requests", json_encode([
                'method' => $method, 'target' => $target, 'key' => $key[1] ?? '', 'body' => $body, 'refused' => $wrong,
            ])."\n", FILE_APPEND);
            $response = $wrong === null ? $answer($request) : $respond(400, (string) json_encode(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT']]));
            if ($response !== null) {
                @fwrite($client['socket'], $response);
                fclose($client['socket']);
                unset($clients[$id]);

                continue;
            }
        }
        if (feof($client['socket'])) {
            fclose($client['socket']);
            unset($clients[$id]);

            continue;
        }
        $clients[$id] = $client;
    }
}
