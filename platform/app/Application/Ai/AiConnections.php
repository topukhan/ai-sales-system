<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Tenancy\Models\AiProviderConfig;
use Illuminate\Contracts\Encryption\DecryptException;

/** Whether a shop has an AI, and which. Only the merchant's own key counts: there is no key of this server. */
final class AiConnections
{
    public function __construct(private readonly AiProviders $providers) {}

    /** @return ?AiCredentials Null when nothing may be asked. Read for every turn, so a change counts at once. */
    public function for(int $tenantId, int $shopId): ?AiCredentials
    {
        $saved = AiProviderConfig::usedBy($tenantId, $shopId);
        if ($saved === null || ! $this->providers->has((string) $saved->provider)) {
            return null;
        }

        try {
            $key = trim((string) $saved->encrypted_api_key);
        } catch (DecryptException $e) {
            // Saved with another APP_KEY. A new message of a customer must still reach the inbox.
            report($e);

            return null;
        }
        $model = trim((string) $saved->model);

        return $key === '' ? null
            : new AiCredentials((string) $saved->provider, $model === '' ? $this->providers->defaultModel((string) $saved->provider) : $model, $key);
    }
}
