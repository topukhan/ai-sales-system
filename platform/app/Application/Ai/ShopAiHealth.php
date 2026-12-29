<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\Enums\AiFailure;
use Illuminate\Support\Facades\DB;

/**
 * The last failure of a shop's AI, for its setup page. Each write is one statement of its own, outside any transaction:
 * holding a shop's row while holding a chat would deadlock with every message that is saved.
 */
final class ShopAiHealth
{
    public function __construct(private readonly AiConnections $connections) {}

    public function failed(int $tenantId, int $shopId, AiCredentials $asked, AiFailure $failure): void
    {
        $now = $this->connections->for($tenantId, $shopId);
        // The key or the model was changed while the old one was asked: this says nothing about the new one.
        if ($now?->apiKey !== $asked->apiKey || $now->model !== $asked->model) {
            return;
        }
        $shop = DB::table('shops')->where('tenant_id', $tenantId)->where('id', $shopId);
        (clone $shop)->whereNull('ai_failing_since')->update(['ai_failing_since' => now()]);
        $shop->update(['ai_failure_code' => $failure->value]);
    }

    public function clear(int $tenantId, int $shopId): void
    {
        DB::table('shops')->where('tenant_id', $tenantId)->where('id', $shopId)->whereNotNull('ai_failure_code')
            ->update(['ai_failure_code' => null, 'ai_failing_since' => null]);
    }
}
