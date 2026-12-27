<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

final readonly class AiGenerationResponse
{
    /** @param list<array{name: string, arguments: array<string, mixed>}> $toolCalls */
    public function __construct(
        public ?string $replyText,
        public string $intent = 'general',
        public bool $handoffRequested = false,
        public ?string $handoffReason = null,
        public array $toolCalls = [],
    ) {}
}
