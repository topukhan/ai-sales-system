<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Contracts\ProductSourceAdapter;
use App\Domain\Catalog\DTOs\NormalizedCatalogItem;
use App\Domain\Catalog\Exceptions\InvalidCatalogPayloadException;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Catalog\Models\ProductSource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class HttpExternalProductSourceAdapter implements ProductSourceAdapter
{
    public function __construct(
        private readonly CatalogPayloadNormalizer $normalizer,
        private readonly int $timeoutSeconds = 5,
        private readonly int $maxRetries = 2,
        private readonly int $retrySleepMs = 50,
    ) {}

    public function fetchProduct(ProductSource $source, string $externalProductId): NormalizedCatalogItem
    {
        $baseUrl = $this->requireSecureBaseUrl($source);
        $token = $this->requireToken($source);
        $url = rtrim($baseUrl, '/').'/products/'.rawurlencode($externalProductId);

        $json = $this->performGet($source, $url, $token, 'product');

        try {
            return $this->normalizer->normalize($json);
        } catch (InvalidCatalogPayloadException $e) {
            $this->auditFailure($source, 'invalid_payload', 200);
            throw new ProductSourceUnavailableException('External merchant API returned invalid product payload.', 0, $e);
        }
    }

    /** @return list<NormalizedCatalogItem> */
    public function fetchCatalog(ProductSource $source): array
    {
        $baseUrl = $this->requireSecureBaseUrl($source);
        $token = $this->requireToken($source);
        $url = rtrim($baseUrl, '/').'/products';

        $json = $this->performGet($source, $url, $token, 'catalog');
        $items = $json['items'] ?? null;
        if (! is_array($items)) {
            $this->auditFailure($source, 'invalid_catalog_list', 200);
            throw new ProductSourceUnavailableException('External merchant API returned invalid catalog list.');
        }

        $normalized = [];
        try {
            foreach ($items as $entry) {
                if (! is_array($entry)) {
                    throw new InvalidCatalogPayloadException('Catalog item must be an object.');
                }
                $normalized[] = $this->normalizer->normalize($entry);
            }
        } catch (InvalidCatalogPayloadException $e) {
            $this->auditFailure($source, 'invalid_payload', 200);
            throw new ProductSourceUnavailableException('External merchant API returned invalid catalog item.', 0, $e);
        }

        return $normalized;
    }

    /** @return array<string, mixed> */
    private function performGet(ProductSource $source, string $url, string $token, string $operation): array
    {
        $attempt = 0;
        $lastStatus = 0;

        while ($attempt <= $this->maxRetries) {
            $attempt++;
            try {
                /** @var Response $response */
                $response = Http::timeout($this->timeoutSeconds)
                    ->acceptJson()
                    ->withToken($token)
                    ->get($url);

                $lastStatus = $response->status();
                if ($response->successful()) {
                    $decoded = $response->json();
                    if (! is_array($decoded)) {
                        $this->auditFailure($source, 'invalid_json', $lastStatus);
                        throw new ProductSourceUnavailableException('External merchant API returned non-JSON payload.');
                    }

                    return $decoded;
                }

                // Do not retry 4xx client errors (401/403/404); fail closed immediately.
                if ($lastStatus >= 400 && $lastStatus < 500) {
                    $this->auditFailure($source, "http_{$lastStatus}_{$operation}", $lastStatus);
                    throw new ProductSourceUnavailableException("External merchant API rejected request with HTTP {$lastStatus}.");
                }
            } catch (ConnectionException) {
                $lastStatus = 0;
            }

            if ($attempt <= $this->maxRetries && $this->retrySleepMs > 0) {
                usleep($this->retrySleepMs * 1000);
            }
        }

        $this->auditFailure($source, $lastStatus === 0 ? "timeout_or_network_{$operation}" : "http_{$lastStatus}_{$operation}", $lastStatus);
        throw new ProductSourceUnavailableException('External merchant API unavailable after retries.');
    }

    private function requireSecureBaseUrl(ProductSource $source): string
    {
        $url = trim((string) ($source->base_url ?? ''));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);

        if ($scheme !== 'https' || $host === '') {
            $this->auditFailure($source, 'insecure_or_missing_url', 0);
            throw new ProductSourceUnavailableException('External merchant API requires an HTTPS base_url.');
        }

        return $url;
    }

    private function requireToken(ProductSource $source): string
    {
        $token = trim((string) ($source->encrypted_api_token ?? ''));
        if ($token === '') {
            $this->auditFailure($source, 'missing_api_token', 0);
            throw new ProductSourceUnavailableException('External merchant API credentials are not configured.');
        }

        return $token;
    }

    private function auditFailure(ProductSource $source, string $errorCode, int $httpStatus): void
    {
        // Strictly sanitized metadata: zero tokens, zero raw URLs/bodies.
        AuditLog::query()->create([
            'tenant_id' => $source->tenant_id,
            'shop_id' => $source->shop_id,
            'actor_type' => 'system',
            'actor_id' => null,
            'event' => 'sync.fetch_failed',
            'subject_type' => 'product_source',
            'subject_id' => $source->id,
            'metadata' => ['error_code' => $errorCode, 'http_status' => $httpStatus],
        ]);
    }
}
