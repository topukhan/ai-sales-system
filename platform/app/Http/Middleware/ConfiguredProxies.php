<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Trusts the proxies this server's setting names, none by default. Behind a proxy that is not named, every visitor
 * seems to come from one address and shares its limits.
 */
final class ConfiguredProxies extends TrustProxies
{
    protected function proxies(): ?string
    {
        $proxies = (string) config('security.trusted_proxies');

        return $proxies === '' ? null : $proxies;
    }
}
