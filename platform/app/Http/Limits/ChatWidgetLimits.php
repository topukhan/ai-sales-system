<?php

declare(strict_types=1);

namespace App\Http\Limits;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits of the website chat, per minute, always within one widget, so that other shops go on. The narrow limits come
 * first: a request they refuse does not count for the widget as a whole.
 */
final class ChatWidgetLimits
{
    public static function register(): void
    {
        RateLimiter::for('chat-widget-sessions', fn (Request $request): array => [
            self::limit($request, 'sessions', 'address', (string) $request->ip()),
            self::limit($request, 'sessions_total', 'total'),
        ]);
        RateLimiter::for('chat-widget-preflight', fn (Request $request): Limit => self::limit($request, 'reads_address', 'address', (string) $request->ip()));
        foreach (['messages', 'reads'] as $kind) {
            RateLimiter::for("chat-widget-{$kind}", fn (Request $request): array => [
                // Customers on mobile networks often share an address, so the visitor has the main limit.
                self::limit($request, $kind, 'visitor', hash('sha256', (string) $request->bearerToken())),
                self::limit($request, "{$kind}_address", 'address', (string) $request->ip()),
                self::limit($request, "{$kind}_total", 'total'),
            ]);
        }
    }

    private static function limit(Request $request, string $setting, string $scope, string $who = ''): Limit
    {
        return Limit::perMinute((int) config("rate_limits.chat_widget_{$setting}"))
            ->by("{$scope}|{$request->route('publicId')}|{$who}");
    }
}
