<?php

declare(strict_types=1);

namespace App\Http\Middleware\Webhooks;

use App\Application\Messaging\WorkFailed;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Limits webhooks as long as the counter works. The counter is in the cache, which may be the same Redis as the queue:
 * when that is down, a webhook must still be saved. The signature is checked in either case.
 */
final class ThrottleWebhooks extends ThrottleRequests
{
    /** @param  Closure(mixed): Response  $next */
    public function handle($request, Closure $next, $limiterName = '', $decayMinutes = 1, $prefix = ''): Response
    {
        $response = null;
        $answer = static function ($request) use ($next, &$response): Response {
            return $response = $next($request);
        };

        try {
            // Three arguments: with more, Laravel does not look for a limiter of this name.
            return parent::handle($request, $answer, $limiterName);
        } catch (ThrottleRequestsException|HttpResponseException $tooMany) {
            throw $tooMany;
        } catch (Throwable $e) {
            report(WorkFailed::during('Counting webhooks', $e));

            // Counting may also fail after the webhook was handled. Its answer stands, and it is not handled twice.
            return $response ?? $next($request);
        }
    }
}
