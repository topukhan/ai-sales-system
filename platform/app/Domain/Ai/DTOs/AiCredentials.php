<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

use JsonSerializable;
use SensitiveParameter;

/** The key of one shop for one provider, with the model to use. */
final readonly class AiCredentials implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public string $model,
        #[SensitiveParameter] public string $apiKey,
    ) {}

    /** @return array<string, string> */
    public function jsonSerialize(): array
    {
        return ['provider' => $this->provider, 'model' => $this->model, 'apiKey' => '[REDACTED]'];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }
}
