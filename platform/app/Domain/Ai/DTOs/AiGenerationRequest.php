<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

final readonly class AiGenerationRequest
{
    /**
     * @param  list<array<string, mixed>>  $catalogSnapshot
     * @param  list<array{role: string, body: string}>  $recentMessages
     * @param  list<string>  $allowedTools
     */
    public function __construct(
        public int $tenantId,
        public int $shopId,
        public int $conversationId,
        public string $customerMessage,
        public int $policyVersion,
        public ?string $refundPolicyText,
        public string $deliverySummary,
        public array $catalogSnapshot,
        public array $recentMessages,
        public array $allowedTools,
    ) {}
}
