<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Application\Audit\AuditedTransaction;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Access\AccessGrant;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Exceptions\TeamChangeRejectedException;
use App\Domain\Tenancy\Models\MembershipShopScope;
use App\Domain\Tenancy\Models\TenantMembership;

final class TeamMembershipService
{
    private const BATCH = 500;

    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly TeamGuard $guard,
    ) {}

    /** @throws TeamChangeRejectedException */
    public function changeAccess(int $tenantId, int $actorUserId, int $membershipId, AccessGrant $grant): TenantMembership
    {
        return $this->transaction->run(function () use ($tenantId, $actorUserId, $membershipId, $grant): TenantMembership {
            $actor = $this->guard->lockAsManager($tenantId, $actorUserId);
            $target = $this->find($tenantId, $membershipId);
            $this->guard->requireRole($actor, Role::from((string) $target->role));
            $this->guard->requireRole($actor, $grant->role);
            $this->guard->requireShops($tenantId, $grant);
            if ($grant->role !== Role::Owner) {
                $this->keepAnOwner($target, $actorUserId, 'change_access');
            }

            $before = $this->grantOf($target);
            if ($before != $grant) {
                $target->update(['role' => $grant->role->value, 'scope_type' => $grant->scopeType->value]);
                $this->replaceShops($target, $grant);
                $this->audit('membership.access_changed', $target, $actorUserId, [
                    'from' => $before->toArray(),
                    'to' => $grant->toArray(),
                    'unassigned_conversations' => $this->unassignChats($target, $actorUserId, 'access_changed', $grant),
                ]);
            }

            return $target->fresh('shopScopes');
        });
    }

    /**
     * Unassigns the person's chats and removes their access. Messages, audit rows, policies and payments keep their name.
     *
     * @throws TeamChangeRejectedException
     */
    public function remove(int $tenantId, int $actorUserId, int $membershipId): void
    {
        $this->transaction->run(function () use ($tenantId, $actorUserId, $membershipId): void {
            $actor = $this->guard->lockAsManager($tenantId, $actorUserId);
            $target = $this->find($tenantId, $membershipId);
            $this->guard->requireRole($actor, Role::from((string) $target->role));
            $this->keepAnOwner($target, $actorUserId, 'remove');

            $unassigned = $this->unassignChats($target, $actorUserId, 'member_removed');
            $target->delete();

            $this->audit('membership.removed', $target, $actorUserId, ['role' => $target->role, 'unassigned_conversations' => $unassigned]);
        });
    }

    /** Call only inside a transaction that holds the exclusive tenant lock and has checked the grant. */
    public function add(int $tenantId, int $userId, AccessGrant $grant): TenantMembership
    {
        $membership = TenantMembership::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'role' => $grant->role->value,
            'scope_type' => $grant->scopeType->value,
        ]);
        $this->replaceShops($membership, $grant);

        return $membership;
    }

    private function find(int $tenantId, int $membershipId): TenantMembership
    {
        return TenantMembership::query()->where('tenant_id', $tenantId)->where('id', $membershipId)->firstOrFail();
    }

    /** @throws TeamChangeRejectedException */
    private function keepAnOwner(TenantMembership $target, int $actorUserId, string $attempt): void
    {
        if ($target->role !== Role::Owner->value) {
            return;
        }

        $hasAnotherOwner = TenantMembership::query()
            ->where('tenant_id', $target->tenant_id)
            ->where('role', Role::Owner->value)
            ->where('id', '!=', $target->id)
            ->exists();

        if (! $hasAnotherOwner) {
            throw new TeamChangeRejectedException(
                'A business needs at least one owner. Make someone else an owner first.',
                $this->entry('membership.change_rejected', $target, $actorUserId, ['reason' => 'last_owner', 'attempt' => $attempt]),
            );
        }
    }

    /** Frees the chats the person can no longer see, all of them when no access is left, so another member can take them. Each gets an audit row. */
    private function unassignChats(TenantMembership $target, int $actorUserId, string $reason, ?AccessGrant $remaining = null): int
    {
        if ($remaining?->scopeType === ScopeType::Tenant) {
            return 0;
        }

        $shopOfChat = Conversation::query()
            ->where('tenant_id', $target->tenant_id)
            ->where('assigned_user_id', $target->user_id)
            ->whereNotIn('shop_id', $remaining->shopIds ?? [])
            ->orderBy('id')->lockForUpdate()->pluck('shop_id', 'id');
        foreach ($shopOfChat->chunk(self::BATCH) as $chats) {
            Conversation::query()->whereKey($chats->keys())->update(['assigned_user_id' => null]);
            AuditLog::recordMany($chats->map(static fn (int $shopId, int $chatId): AuditEntry => new AuditEntry(
                tenantId: (int) $target->tenant_id,
                event: 'conversation.unassigned',
                subjectType: 'conversation',
                subjectId: $chatId,
                actorUserId: $actorUserId,
                shopId: $shopId,
                metadata: ['user_id' => (int) $target->user_id, 'reason' => $reason],
            ))->values()->all());
        }

        return $shopOfChat->count();
    }

    private function grantOf(TenantMembership $membership): AccessGrant
    {
        return AccessGrant::stored(
            Role::from((string) $membership->role),
            ScopeType::from((string) $membership->scope_type),
            $membership->shopScopes()->pluck('shop_id')->all(),
        );
    }

    private function replaceShops(TenantMembership $membership, AccessGrant $grant): void
    {
        $membership->shopScopes()->delete();

        foreach ($grant->shopIds as $shopId) {
            MembershipShopScope::query()->create([
                'tenant_id' => $membership->tenant_id,
                'membership_id' => $membership->id,
                'shop_id' => $shopId,
            ]);
        }
    }

    /** @param  array<string, mixed>  $metadata */
    private function audit(string $event, TenantMembership $membership, int $actorUserId, array $metadata): void
    {
        AuditLog::record($this->entry($event, $membership, $actorUserId, $metadata));
    }

    /** @param  array<string, mixed>  $metadata */
    private function entry(string $event, TenantMembership $membership, int $actorUserId, array $metadata): AuditEntry
    {
        return new AuditEntry(
            tenantId: (int) $membership->tenant_id,
            event: $event,
            subjectType: 'membership',
            subjectId: (int) $membership->id,
            actorUserId: $actorUserId,
            metadata: ['user_id' => (int) $membership->user_id, ...$metadata],
        );
    }
}
