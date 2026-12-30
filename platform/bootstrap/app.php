<?php

use App\Http\Middleware\ConfiguredProxies;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\Widget\ResolveVisitor;
use App\Http\Middleware\Widget\ResolveWidget;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('web')->group(base_path(config('app.legacy_v1') ? 'routes/legacy.php' : 'routes/merchant.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: ['api/widget/*', 'api/messenger/webhook', 'webhooks/*']);
        $middleware->append(SecurityHeaders::class);
        $middleware->replace(TrustProxies::class, ConfiguredProxies::class);
        // For what a known website visitor asks: sending, and reading. The limit comes before the database is asked.
        $middleware->group('chat-visitor-send', [ResolveWidget::class, 'throttle:chat-widget-messages', ResolveVisitor::class]);
        $middleware->group('chat-visitor-read', [ResolveWidget::class, 'throttle:chat-widget-reads', ResolveVisitor::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A refused form is shown again with its input, which is kept in the session. Never keep these.
        $exceptions->dontFlash(['api_key', 'access_token', 'api_token', 'webhook_secret']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('webhooks/*') || $request->is('widget/*') || $request->expectsJson(),
        );
    })->create();
