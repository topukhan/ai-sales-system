<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Tenancy\TenantContextResolver;
use App\Application\Tenancy\TenantLock;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Enums\Permission;
use Illuminate\Auth\Access\AuthorizationException;

/** The lock under which a member of the team changes a chat. Use it inside a transaction. */
final class InboxAccess
{
    public function __construct(
        private readonly TenantLock $tenantLock,
        private readonly TenantContextResolver $contexts,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    /**
     * The tenant lock comes first, so the team cannot change until this conversation is done. The person's rights are
     * read again: they may have been taken away since the request began.
     *
     * @throws AuthorizationException
     */
    public function lock(int $tenantId, int $shopId, int $conversationId, int $actorUserId): Conversation
    {
        $this->tenantLock->shared($tenantId);
        $conversation = Conversation::query()
            ->where('id', $conversationId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->lockForUpdate()
            ->firstOrFail();
        // Only now: MySQL answers every later question of a transaction as of its first plain read, and that must not be from before the wait.
        $actor = $this->contexts->resolve($tenantId, $actorUserId);
        if ($actor === null || ! $this->authorizer->allows($actor, Permission::ManageInbox, $shopId)) {
            throw new AuthorizationException;
        }

        return $conversation;
    }
}
