<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Meta\FetchedPicture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Fetches a picture whose address came in a webhook. The address is not trusted: only HTTPS to Meta's hosts, no
 * redirects, no token, at most 5 MB, and the content must be an image. Nothing of the address is logged.
 */
final class MetaAttachment
{
    private const LARGEST = 5 * 1024 * 1024;

    private const CONNECT_SECONDS = 3;

    private const SECONDS = 20;

    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    public function picture(#[SensitiveParameter] string $url): FetchedPicture
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('A request to Meta must not hold database locks.');
        }
        if (! $this->isMetas($url)) {
            return FetchedPicture::refused();
        }
        $isTooLarge = false;
        $limit = static function (int $size) use (&$isTooLarge): void {
            if ($size > self::LARGEST) {
                $isTooLarge = true;
                throw new RuntimeException('Too large.');
            }
        };

        try {
            $response = Http::withoutRedirecting()->connectTimeout(self::CONNECT_SECONDS)->timeout(self::SECONDS)->withOptions([
                // Stops the transfer itself, whether the length is announced or not.
                'on_headers' => static fn (ResponseInterface $head) => $limit((int) $head->getHeaderLine('Content-Length')),
                'progress' => static fn (int $total, int $received) => $limit(max($total, $received)),
            ])->get($url);
        } catch (Throwable) {
            return $isTooLarge ? FetchedPicture::refused() : FetchedPicture::tryLater();
        }

        if (in_array($response->status(), [408, 429], true) || $response->serverError()) {
            return FetchedPicture::tryLater();
        }

        return $response->status() === 200 ? $this->checked($response->body()) : FetchedPicture::refused();
    }

    private function isMetas(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || ($parts['port'] ?? 443) !== 443) {
            return false;
        }
        // Only letters, digits, dots and hyphens, so no other spelling can name another host.
        $host = strtolower($parts['host'] ?? '');
        if (preg_match('/^[a-z0-9.\-]+$/D', $host) !== 1) {
            return false;
        }

        return array_filter((array) config('meta.attachment_hosts'), static fn (string $allowed): bool => $host === $allowed || str_ends_with($host, ".{$allowed}")) !== [];
    }

    private function checked(string $bytes): FetchedPicture
    {
        if (strlen($bytes) > self::LARGEST) {
            return FetchedPicture::refused();
        }
        $facts = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $extension = $facts === false ? null : self::TYPES[$facts[2]] ?? null;

        return $extension === null ? FetchedPicture::refused() : FetchedPicture::received($bytes, $extension);
    }
}
