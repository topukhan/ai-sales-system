<?php

declare(strict_types=1);

namespace App\Domain\Channels\Web;

/**
 * The address of a website as a browser names it: scheme, host and port, nothing else. One spelling for each, so that
 * an address is either on the shop's list or not. Anything unclear is no address.
 */
final class WebsiteAddress
{
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** @param  bool  $allowsLocal  Plain http for this computer, on a test server. */
    public function __construct(private readonly bool $allowsLocal) {}

    public function normalize(?string $address): ?string
    {
        $address = trim((string) $address);
        $parts = $address === '' || preg_match('/\s/', $address) === 1 ? false : parse_url($address);
        if ($parts === false || ! $this->isBare($parts)) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        $port = $parts['port'] ?? null;
        if (! $this->isHost($host) || ! $this->isAllowedScheme($scheme, $host) || $port === 0) {
            return null;
        }

        $usual = $scheme === 'https' ? 443 : 80;

        return "{$scheme}://{$host}".($port === null || $port === $usual ? '' : ":{$port}");
    }

    /** @param  array<array-key, mixed>  $list  Addresses as they were saved. */
    public function isListed(?string $address, array $list): bool
    {
        $wanted = $this->normalize($address);

        return $wanted !== null && in_array($wanted, array_map(
            fn (mixed $entry): ?string => is_string($entry) ? $this->normalize($entry) : null,
            $list,
        ), true);
    }

    /** @param  array<string, int|string>  $parts */
    private function isBare(array $parts): bool
    {
        return ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    private function isAllowedScheme(string $scheme, string $host): bool
    {
        return $scheme === 'https' || $scheme === 'http' && $this->allowsLocal && in_array($host, self::LOCAL_HOSTS, true);
    }

    private function isHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/D', $host) === 1;
    }
}
