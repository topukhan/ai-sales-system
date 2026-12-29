<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

final readonly class AiCredentials
{
    public function __construct(
        public string $provider,
        public string $model,
        public string $apiKey,
    ) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'apiKey' => '[REDACTED]',
        ];
    }
}
