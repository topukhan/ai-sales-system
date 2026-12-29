<?php

declare(strict_types=1);

namespace App\Domain\Ai\Contracts;

use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\Exceptions\AiFailedException;

/** One request to one AI provider. A gateway keeps nothing between requests: everything it needs is in the request. */
interface AiGatewayContract
{
    /** @throws AiFailedException Without the key and without any text of the provider. */
    public function answer(AiRequest $request): AiAnswer;
}
