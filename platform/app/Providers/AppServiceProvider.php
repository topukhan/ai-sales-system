<?php

namespace App\Providers;

use App\Ai\AiProvider;
use App\Ai\FakeProvider;
use App\Ai\GeminiProvider;
use Illuminate\Support\ServiceProvider;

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
        //
    }
}
