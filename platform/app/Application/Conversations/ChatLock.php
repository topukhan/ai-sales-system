<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Tenancy\TenantLock;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;
use Closure;
use Illuminate\Support\Facades\DB;

/** Locks one chat in the order every worker uses: tenant, the customer's identity at the channel, conversation. */
final class ChatLock
{
    public function __construct(private readonly TenantLock $tenantLock) {}

    /**
     * @template T
     *
     * @param  Closure(Conversation, ?ChannelIdentity): T  $work  May run again after a deadlock.
     * @return T
     */
    public function run(int $conversationId, Closure $work, bool $withIdentity = false): mixed
    {
        // Unlocked, but neither the tenant nor the customer of a chat ever changes.
        $chat = Conversation::query()->whereKey($conversationId)->firstOrFail(['id', 'tenant_id', 'channel_identity_id']);

        return DB::transaction(function () use ($chat, $work, $withIdentity): mixed {
            $this->tenantLock->shared((int) $chat->tenant_id);
            $identity = $withIdentity ? ChannelIdentity::query()->whereKey($chat->channel_identity_id)->lockForUpdate()->firstOrFail() : null;

            return $work(Conversation::query()->whereKey($chat->id)->lockForUpdate()->firstOrFail(), $identity);
        }, 3);
    }
}
