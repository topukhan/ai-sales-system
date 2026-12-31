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
 * Fetches the picture of an attachment. Its address is not trusted: only HTTPS to Meta's hosts, no redirects, at most
 * 5 MB, and the content must be an image. A token goes with it only on WhatsApp, which requires one. Nothing of the
 * address or the token is logged.
 */
final class MetaAttachment
{
    private const LARGEST = 5 * 1024 * 1024;

    private const CONNECT_SECONDS = 3;

    private const SECONDS = 20;

    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    public function __construct(private readonly MetaGraph $graph) {}

    /** Messenger names the address in the webhook. */
    public function picture(#[SensitiveParameter] string $url): FetchedPicture
    {
        return $this->download($url, null);
    }

    /** WhatsApp names an ID. Its address lasts 5 minutes, so it is asked for at every attempt. */
    public function whatsAppPicture(string $mediaId, string $phoneNumberId, #[SensitiveParameter] string $token): FetchedPicture
    {
        // The ID came from outside and becomes part of a path.
        if (preg_match('/^\d{1,64}$/D', $mediaId) !== 1) {
            return FetchedPicture::refused();
        }
        $answer = $this->graph->get($mediaId, $token, ['phone_number_id' => $phoneNumberId]);
        $url = is_string($answer->data['url'] ?? null) ? $answer->data['url'] : '';
        if ($url !== '') {
            return $this->download($url, $token);
        }
        $mayWorkLater = $answer->trouble !== null || in_array($answer->status, [401, 408, 429], true) || $answer->status >= 500;

        return $mayWorkLater ? FetchedPicture::tryLater() : FetchedPicture::refused();
    }

    private function download(#[SensitiveParameter] string $url, #[SensitiveParameter] ?string $token): FetchedPicture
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
            $request = $token === null ? Http::withoutRedirecting() : Http::withoutRedirecting()->withToken($token);
            $response = $request->connectTimeout(self::CONNECT_SECONDS)->timeout(self::SECONDS)->withOptions([
                // Stops the transfer itself, whether the length is announced or not.
                'on_headers' => static fn (ResponseInterface $head) => $limit((int) $head->getHeaderLine('Content-Length')),
                'progress' => static fn (int $total, int $received) => $limit(max($total, $received)),
            ])->get($url);
        } catch (Throwable) {
            return $isTooLarge ? FetchedPicture::refused() : FetchedPicture::tryLater();
        }

        // WhatsApp answers 404 when the address has expired; the next attempt asks for a new one.
        $hasExpired = $token !== null && $response->status() === 404;
        if ($hasExpired || in_array($response->status(), [408, 429], true) || $response->serverError()) {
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
