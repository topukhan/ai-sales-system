<?php

namespace App\Providers;

use App\Ai\AiProvider;
use App\Ai\FakeProvider;
use App\Ai\GeminiProvider;
use App\Application\Ai\SalesTurnResponder;
use App\Application\Audit\AuditedTransaction;
use App\Application\Conversations\Turns\FixedTextResponder;
use App\Application\Conversations\Turns\NoResponder;
use App\Application\Messaging\AutoReply;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Catalog\Contracts\ProductSourceResolver;
use App\Domain\Channels\Contracts\ChannelSender;
use App\Domain\Channels\Contracts\NumberAccess;
use App\Domain\Channels\Contracts\PageAccess;
use App\Domain\Channels\Sending\ChannelSenders;
use App\Domain\Channels\Web\WebsiteAddress;
use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Policies\AccessPolicy;
use App\Http\Limits\ChatWidgetLimits;
use App\Infrastructure\Catalog\ProductSourceAdapterResolver;
use App\Infrastructure\Meta\MessengerSender;
use App\Infrastructure\Meta\MetaPages;
use App\Infrastructure\Meta\WhatsAppNumbers;
use App\Infrastructure\Meta\WhatsAppSender;
use App\Messenger\GraphMessengerClient;
use App\Messenger\MessengerClient;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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
        $this->app->bind(MessengerClient::class, GraphMessengerClient::class);
        $this->app->bind(ProductSourceResolver::class, ProductSourceAdapterResolver::class);
        $this->app->bind(TurnResponder::class, fn ($app): TurnResponder => match ($app->make(MessagingSettings::class)->autoReply()) {
            AutoReply::Off => new NoResponder,
            AutoReply::Fixed => new FixedTextResponder($app->make(MessagingSettings::class)->autoReplyText()),
            AutoReply::Ai => $app->make(SalesTurnResponder::class),
        });
        $this->app->bind(ChannelSender::class, MessengerSender::class);
        $this->app->bind(ChannelSenders::class, fn ($app) => new ChannelSenders([
            'messenger' => $app->make(ChannelSender::class),
            'whatsapp' => $app->make(WhatsAppSender::class),
        ]));
        $this->app->bind(PageAccess::class, MetaPages::class);
        $this->app->bind(NumberAccess::class, WhatsAppNumbers::class);
        $this->app->bind(WebsiteAddress::class, fn ($app) => new WebsiteAddress($app->environment('local', 'testing')));
        // Shared, so that a change made inside another change knows it is not the outermost one.
        $this->app->scoped(AuditedTransaction::class);
        $this->app->scoped(ContextStore::class, fn () => new ContextStore);
        $this->app->singleton(RoleScopeAuthorizer::class, fn () => new RoleScopeAuthorizer);
        $this->app->scoped(AccessPolicy::class, fn ($app) => new AccessPolicy($app->make(ContextStore::class), $app->make(RoleScopeAuthorizer::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (Permission::cases() as $action) {
            Gate::define($action->value, fn (User $user, ?int $shopId = null): bool => app(AccessPolicy::class)->allows($user, $action, $shopId));
        }

        ChatWidgetLimits::register();

        // Widget limits keyed by IP + widget public_id (tenant-aware): one
        // widget exhausted from an IP does not block another merchant's
        // widget from the same IP. Limits read from config per request.
        $widgetKey = fn (Request $r) => $r->ip().'|'.(string) $r->route('publicId');
        // Two layers per widget endpoint: per-IP cap + per-widget global cap
        // (all IPs), bounding distributed floods against one merchant.
        $widgetLimits = fn (string $name) => fn (Request $r) => [
            Limit::perMinute(config("rate_limits.widget_{$name}"))->by($widgetKey($r)),
            Limit::perMinute(config("rate_limits.widget_{$name}_global"))
                ->by('global|'.(string) $r->route('publicId')),
        ];
        RateLimiter::for('widget-bootstrap', $widgetLimits('bootstrap'));
        RateLimiter::for('widget-conversations', $widgetLimits('conversations'));
        RateLimiter::for('widget-messages', $widgetLimits('messages'));
        RateLimiter::for('widget-fetch', $widgetLimits('fetch'));
        RateLimiter::for('messenger-webhook', fn (Request $r) => Limit::perMinute(config('rate_limits.messenger_webhook'))->by($r->ip()));
        RateLimiter::for('whatsapp-webhook', fn (Request $r) => Limit::perMinute(config('rate_limits.whatsapp_webhook'))->by($r->ip()));
        RateLimiter::for('auth-login', fn (Request $r) => Limit::perMinute(config('rate_limits.auth_login'))->by($r->ip().'|'.Str::lower((string) $r->input('email'))));
        RateLimiter::for('auth-register', fn (Request $r) => Limit::perMinute(config('rate_limits.auth_register'))->by($r->ip()));
        RateLimiter::for('tenant-create', fn (Request $r) => Limit::perMinute(config('rate_limits.tenant_create'))->by((string) $r->user()?->getAuthIdentifier()));
        RateLimiter::for('invitation-create', fn (Request $r) => Limit::perMinute(config('rate_limits.invitation_create'))->by((string) $r->user()?->getAuthIdentifier()));
        RateLimiter::for('invitation-accept', fn (Request $r) => Limit::perMinute(config('rate_limits.invitation_accept'))->by($r->ip()));
        RateLimiter::for('auth-forgot', fn (Request $r) => Limit::perMinute(config('rate_limits.auth_forgot'))->by($r->ip().'|'.Str::lower((string) $r->input('email'))));
        RateLimiter::for('auth-reset', fn (Request $r) => Limit::perMinute(config('rate_limits.auth_reset'))->by($r->ip()));
    }
}
