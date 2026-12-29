<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog;

use App\Domain\Catalog\DTOs\NormalizedCatalogItem;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\InvalidCatalogPayloadException;
use Carbon\CarbonImmutable;
use Throwable;

final class CatalogPayloadNormalizer
{
    /** @param array<string, mixed> $payload */
    public function normalize(array $payload): NormalizedCatalogItem
    {
        $externalId = is_string($payload['external_product_id'] ?? null)
            ? trim($payload['external_product_id'])
            : '';
        $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
        $rawPrice = $payload['price'] ?? null;

        if ($externalId === '' || $name === '' || ! is_numeric($rawPrice) || (float) $rawPrice < 0) {
            throw new InvalidCatalogPayloadException('External catalog payload is missing valid external_product_id, name, or non-negative price.');
        }

        [$sourceType, $availabilityStatus, $stockCount] = $this->normalizeAvailability($payload);
        $sourceVersion = $this->normalizeVersion($payload['source_version'] ?? null);
        $occurredAt = $this->normalizeOccurredAt($payload['occurred_at'] ?? null);

        return new NormalizedCatalogItem(
            externalProductId: $externalId,
            name: $name,
            price: number_format((float) $rawPrice, 2, '.', ''),
            isActive: array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
            sourceType: $sourceType,
            availabilityStatus: $availabilityStatus,
            stockCount: $stockCount,
            sourceVersion: $sourceVersion,
            occurredAt: $occurredAt,
            sku: is_string($payload['sku'] ?? null) ? trim($payload['sku']) : null,
            description: is_string($payload['description'] ?? null) ? trim($payload['description']) : null,
        );
    }

    /** @param array<string, mixed> $payload @return array{0: string, 1: AvailabilityStatus, 2: ?int} */
    private function normalizeAvailability(array $payload): array
    {
        if (array_key_exists('stock_count', $payload) && $payload['stock_count'] !== null) {
            if (! is_int($payload['stock_count']) && ! ctype_digit((string) $payload['stock_count'])) {
                throw new InvalidCatalogPayloadException('stock_count must be a non-negative integer.');
            }
            $count = (int) $payload['stock_count'];
            if ($count < 0) {
                throw new InvalidCatalogPayloadException('stock_count cannot be negative.');
            }

            return ['count', AvailabilityStatus::fromCount($count), $count];
        }

        $status = is_string($payload['availability_status'] ?? null)
            ? AvailabilityStatus::tryFrom($payload['availability_status'])
            : null;
        if ($status === null) {
            throw new InvalidCatalogPayloadException('External catalog payload must supply valid stock_count or availability_status.');
        }

        return ['status', $status, null];
    }

    private function normalizeVersion(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        if ((! is_int($raw) && ! ctype_digit((string) $raw)) || (int) $raw <= 0) {
            throw new InvalidCatalogPayloadException('source_version must be a positive integer.');
        }

        return (int) $raw;
    }

    private function normalizeOccurredAt(mixed $raw): ?CarbonImmutable
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidCatalogPayloadException('occurred_at must be an ISO-8601 timestamp string.');
        }

        try {
            return CarbonImmutable::parse($raw)->utc();
        } catch (Throwable) {
            throw new InvalidCatalogPayloadException('occurred_at is not a valid timestamp.');
        }
    }
}
