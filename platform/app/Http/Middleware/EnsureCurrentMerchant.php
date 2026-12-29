<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCurrentMerchant
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->currentMerchant() === null) {
            abort(403, 'Active merchant context is required.');
        }

        return $next($request);
    }
}
