<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditedTransaction;
use App\Application\Setup\ShopActor;
use App\Application\Tenancy\TenantContextResolver;
use App\Application\Tenancy\TenantLock;
use App\Domain\Audit\AuditEntry;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\Shop;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The locks of everything that orders from a chat, in the order used everywhere: tenant, shop (only when prices are
 * read, so that a change of the catalog or the settings waits), the customer's identity, conversation.
 */
final class OrderLock
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly TenantLock $tenantLock,
        private readonly TenantContextResolver $contexts,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(Conversation): T  $work  May run again after a deadlock, so it loads what it changes itself.
     * @return T
     */
    public function run(int $tenantId, int $shopId, int $conversationId, Closure $work, bool $readsPrices = false): mixed
    {
        // Unlocked, but the customer of a chat never changes. Also answers 404 for a chat of somebody else.
        $identityId = Conversation::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->whereKey($conversationId)->firstOrFail(['id', 'channel_identity_id'])->channel_identity_id;

        return $this->transaction->run(function () use ($tenantId, $shopId, $conversationId, $identityId, $work, $readsPrices): mixed {
            $this->tenantLock->shared($tenantId);
            if ($readsPrices) {
                Shop::query()->where('tenant_id', $tenantId)->whereKey($shopId)->sharedLock()->firstOrFail(['id']);
            }
            ChannelIdentity::query()->whereKey($identityId)->lockForUpdate()->firstOrFail(['id']);

            return $work(Conversation::query()->whereKey($conversationId)->lockForUpdate()->firstOrFail());
        });
    }

    /**
     * For a request of a person, which needs a chat that a person handles, like a manual reply.
     *
     * @template T
     *
     * @param  Closure(Conversation): T  $work
     * @return T
     */
    public function forMember(ShopActor $actor, int $conversationId, Closure $work, bool $readsPrices = false): mixed
    {
        return $this->run($actor->tenantId, (int) $actor->shopId, $conversationId, function (Conversation $chat) use ($actor, $work): mixed {
            // Read after the locks: the rights may have been taken away since the request began.
            $context = $this->contexts->resolve($actor->tenantId, $actor->userId);
            if ($context === null || ! $this->authorizer->allows($context, Permission::ManageOrders, $actor->shopId)) {
                throw new AuthorizationException;
            }
            if ($chat->inbox_status === InboxStatus::Closed->value) {
                $this->reject($chat, $actor, 'chat_closed', 'Reopen the closed chat first.');
            }
            if ($chat->handling_mode !== HandlingMode::Human->value) {
                $this->reject($chat, $actor, 'requires_human_mode', 'Take the chat over before you order for the customer.');
            }

            return $work($chat);
        }, $readsPrices);
    }

    private function reject(Conversation $chat, ShopActor $actor, string $reason, string $message): never
    {
        throw new OrderDomainException($message, 422, new AuditEntry(
            tenantId: $actor->tenantId,
            event: 'order.request_rejected',
            subjectType: 'conversation',
            subjectId: (int) $chat->id,
            actorUserId: $actor->userId,
            shopId: $actor->shopId,
            metadata: ['reason' => $reason],
        ));
    }
}
