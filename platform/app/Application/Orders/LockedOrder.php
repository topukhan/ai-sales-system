<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Setup\ShopActor;
use App\Application\Tenancy\TenantContextResolver;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Context\TenantContext;
use App\Domain\Tenancy\Enums\Permission;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A change of an order by a member: tenant, customer identity, conversation and then the order are locked, and what
 * the member may do is read after that. Version and status of the order count only as read here.
 */
final class LockedOrder
{
    public function __construct(
        private readonly OrderLock $lock,
        private readonly TenantContextResolver $contexts,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(Order, Conversation, TenantContext): T  $work  May run again after a deadlock.
     * @return T
     */
    public function run(ShopActor $actor, int $orderId, Closure $work): mixed
    {
        $own = ['tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId];
        // Unlocked, but the chat of an order never changes. Also answers 404 for an order of somebody else.
        $chatId = (int) Order::query()->where($own)->findOrFail($orderId, ['conversation_id'])->conversation_id;

        return $this->lock->run($actor->tenantId, (int) $actor->shopId, $chatId, function (Conversation $chat) use ($actor, $own, $orderId, $work): mixed {
            $order = Order::query()->where($own)->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $context = $this->contexts->resolve($actor->tenantId, $actor->userId);
            if ($context === null || ! $this->authorizer->allows($context, Permission::ManageOrders, $actor->shopId)) {
                throw new AuthorizationException;
            }

            return $work($order, $chat, $context);
        });
    }
}
