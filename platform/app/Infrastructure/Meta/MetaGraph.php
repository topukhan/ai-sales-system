<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Application\Messaging\MessagingSettings;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use SensitiveParameter;
use Throwable;

/**
 * One request to Meta. It never repeats a request and never throws because of the answer. Exceptions of the HTTP client
 * carry the request, so nothing of them leaves this class.
 */
final class MetaGraph
{
    /** A connection that is used a second time can die, and then curl itself sends the request again. */
    private const NEW_CONNECTION = [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true];

    private const CONNECT_SECONDS = 3;

    public function __construct(private readonly MessagingSettings $settings) {}

    /** @param  array<string, mixed>  $body */
    public function post(string $path, #[SensitiveParameter] string $token, array $body): MetaAnswer
    {
        // An empty array would be sent as a list, not as nothing.
        return $this->request('POST', $path, $token, $body === [] ? [] : ['json' => $body]);
    }

    /** @param  array<string, string>  $query */
    public function get(string $path, #[SensitiveParameter] string $token, #[SensitiveParameter] array $query = []): MetaAnswer
    {
        return $this->request('GET', $path, $token, ['query' => $query]);
    }

    /** @param  array<string, mixed>  $options */
    private function request(string $method, string $path, #[SensitiveParameter] string $token, #[SensitiveParameter] array $options): MetaAnswer
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('A request to Meta must not hold database locks.');
        }
        $secret = (string) config('webhooks.meta_app_secret');
        if ($secret !== '') {
            // Proves that the token is used by the app it was made for.
            $options['query'] = [...$options['query'] ?? [], 'appsecret_proof' => hash_hmac('sha256', $token, $secret)];
        }

        try {
            $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->withOptions(['curl' => self::NEW_CONNECTION])
                ->connectTimeout(self::CONNECT_SECONDS)->timeout($this->settings->metaTimeoutSeconds())
                ->send($method, MetaAddress::base().'/'.config('meta.graph_version').'/'.$path, $options);
        } catch (Throwable $e) {
            return $this->noAnswer($e);
        }

        $data = json_decode($response->body(), true);
        $error = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : null;
        $code = filter_var($error['code'] ?? null, FILTER_VALIDATE_INT);
        $subcode = filter_var($error['error_subcode'] ?? null, FILTER_VALIDATE_INT);

        return new MetaAnswer(
            data: $error === null && is_array($data) ? $data : [],
            error: $code === false ? null : $code.($subcode === false ? '' : "/{$subcode}"),
            status: $response->status(),
        );
    }

    /** A connection that was never made proves that nothing was written: no host found, refused, no encryption agreed. */
    private function noAnswer(Throwable $e): MetaAnswer
    {
        // The HTTP client of Laravel wraps the exception that knows what happened.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectException) {
                return new MetaAnswer(neverLeft: true, trouble: 'no_connection');
            }
            if ($cause instanceof NetworkTimeoutException || $cause instanceof ResponseTimeoutException) {
                return new MetaAnswer(trouble: 'timeout');
            }
        }

        return new MetaAnswer(trouble: 'no_answer');
    }
}
