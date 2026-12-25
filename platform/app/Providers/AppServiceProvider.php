<?php

namespace App\Providers;

use App\Ai\AiProvider;
use App\Ai\FakeProvider;
use App\Ai\GeminiProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AiProvider::class, fn () => config('ai.provider') === 'gemini' ? new GeminiProvider : new FakeProvider);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Widget limits keyed by IP + widget public_id (tenant-aware): one
        // widget exhausted from an IP does not block another merchant's
        // widget from the same IP. Limits read from config per request.
        $widgetKey = fn (Request $r) => $r->ip().'|'.(string) $r->route('publicId');
        RateLimiter::for('widget-bootstrap', fn (Request $r) => Limit::perMinute(config('rate_limits.widget_bootstrap'))->by($widgetKey($r)));
        RateLimiter::for('widget-conversations', fn (Request $r) => Limit::perMinute(config('rate_limits.widget_conversations'))->by($widgetKey($r)));
        RateLimiter::for('widget-messages', fn (Request $r) => Limit::perMinute(config('rate_limits.widget_messages'))->by($widgetKey($r)));
        RateLimiter::for('widget-fetch', fn (Request $r) => Limit::perMinute(config('rate_limits.widget_fetch'))->by($widgetKey($r)));
        RateLimiter::for('auth-login', fn (Request $r) => Limit::perMinute(config('rate_limits.auth_login'))->by($r->ip().'|'.Str::lower((string) $r->input('email'))));
        RateLimiter::for('auth-register', fn (Request $r) => Limit::perMinute(config('rate_limits.auth_register'))->by($r->ip()));
    }
}
