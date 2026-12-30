<?php

declare(strict_types=1);

namespace Tests\Platform;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Compares what the real `php artisan route:list` shows in each mode. */
class VersionRouteListTest extends TestCase
{
    /** Addresses that exist in both modes. `/` and `register` have a different handler in each. */
    private const IN_BOTH = [
        '/', 'data-deletion', 'forgot-password', 'login', 'logout', 'privacy', 'register', 'reset-password',
        'reset-password/{token}', 'storage/{path}', 'terms', 'up',
    ];

    public function test_each_mode_shows_only_its_own_and_the_shared_routes(): void
    {
        $platform = $this->routes('false');
        $legacy = $this->routes('true');

        $common = array_values(array_unique(array_intersect(array_column($platform, 'uri'), array_column($legacy, 'uri'))));
        $this->assertEqualsCanonicalizing(self::IN_BOTH, $common);

        foreach ($platform as $route) {
            $isPlatform = preg_match('#^((merchant|webhooks|widget)/|invitation(/|$))#', $route['uri']) === 1;
            $this->assertTrue($isPlatform || in_array($route['uri'], self::IN_BOTH, true), "v2 mode shows [{$route['uri']}].");
        }
        foreach ($legacy as $route) {
            $this->assertDoesNotMatchRegularExpression('#^(merchant|webhooks|widget|invitation)(/|$)#', $route['uri']);
            $this->assertStringNotContainsString('App\Http\Controllers\Merchant\\', $route['action']);
        }

        $this->assertContains('merchant/shops/{shop}/orders', array_column($platform, 'uri'));
        $this->assertContains('products', array_column($legacy, 'uri'));
        $this->assertSame('App\Http\Controllers\Merchant\RegisterController@store', $this->action($platform, 'POST', 'register'));
        $this->assertSame('App\Http\Controllers\Auth\RegisterController@store', $this->action($legacy, 'POST', 'register'));
    }

    public function test_v2_is_the_default_when_the_setting_is_missing(): void
    {
        $env = (string) file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^APP_LEGACY_V1=false$/m', $env);
        $this->assertMatchesRegularExpression("/env\('APP_LEGACY_V1', false\)/", (string) file_get_contents(config_path('app.php')));

        $this->assertSame(array_column($this->routes('false'), 'uri'), array_column($this->routes(''), 'uri'));
    }

    /** @return list<array{method: string, uri: string, action: string}> */
    private function routes(string $legacyMode): array
    {
        $process = new Process([PHP_BINARY, 'artisan', 'route:list', '--json'], base_path(), ['APP_ENV' => 'local', 'APP_LEGACY_V1' => $legacyMode]);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param  list<array{method: string, uri: string, action: string}>  $routes */
    private function action(array $routes, string $method, string $uri): ?string
    {
        return array_column(array_filter($routes, fn (array $route): bool => $route['method'] === $method), 'action', 'uri')[$uri] ?? null;
    }
}
