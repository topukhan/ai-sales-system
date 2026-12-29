<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/**
 * An attachment is kept as its type and where it is. Nothing here is fetched, and the inbox shows only the type:
 * the reference was written by somebody outside and is not trusted.
 */
final class Attachment
{
    public const TYPES = ['image', 'audio', 'video', 'file', 'sticker', 'location', 'unknown'];

    private const MAX_URL_LENGTH = 2048;

    /** @return array<string, string|float> */
    public static function make(string $type, mixed $url = null, mixed $mediaId = null): array
    {
        return array_filter([
            'type' => in_array($type, self::TYPES, true) ? $type : 'unknown',
            'url' => self::httpsUrl($url),
            'media_id' => Untrusted::text($mediaId, 191),
        ], static fn (string $value): bool => $value !== '');
    }

    /** @return array<string, string|float> */
    public static function location(mixed $latitude, mixed $longitude): array
    {
        $isPlace = is_numeric($latitude) && is_numeric($longitude) && abs((float) $latitude) <= 90 && abs((float) $longitude) <= 180;

        return ['type' => 'location'] + ($isPlace ? ['latitude' => (float) $latitude, 'longitude' => (float) $longitude] : []);
    }

    private static function httpsUrl(mixed $url): string
    {
        $url = Untrusted::text($url);
        $parts = parse_url($url);
        $isUsable = strlen($url) <= self::MAX_URL_LENGTH
            && is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user']);

        return $isUsable ? $url : '';
    }
}
