<?php

declare(strict_types=1);

namespace App\Domain\Ai\Contracts;

use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiGenerationRequest;
use App\Domain\Ai\DTOs\AiGenerationResponse;

interface AiGatewayContract
{
    public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse;
}
