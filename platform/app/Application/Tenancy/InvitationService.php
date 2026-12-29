<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Application\Audit\AuditedTransaction;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Access\AccessGrant;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Exceptions\InvitationUnusableException;
use App\Domain\Tenancy\Exceptions\TeamChangeRejectedException;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Str;

final class InvitationService
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly TeamGuard $guard,
        private readonly TenantLock $tenantLock,
        private readonly TenantContextResolver $contexts,
        private readonly TeamMembershipService $memberships,
    ) {}

    /**
     * The token exists only in the return value. Inviting the same email again replaces the invitation and its token.
     *
     * @return array{TenantInvitation, string}
     *
     * @throws TeamChangeRejectedException
     */
    public function invite(int $tenantId, int $actorUserId, string $email, AccessGrant $grant): array
    {
        $email = self::normaliseEmail($email);
        $token = bin2hex(random_bytes(32));

        $invitation = $this->transaction->run(function () use ($tenantId, $actorUserId, $email, $grant, $token): TenantInvitation {
            $actor = $this->guard->lockAsManager($tenantId, $actorUserId);
            $this->guard->requireRole($actor, $grant->role);
            $this->guard->requireShops($tenantId, $grant);
            if ($this->isMember($tenantId, $email)) {
                throw new TeamChangeRejectedException('This person is already on the team. Change their role instead.');
            }

            $invitation = TenantInvitation::query()->firstOrNew(['tenant_id' => $tenantId, 'email' => $email]);
            if ($invitation->exists && $invitation->isPending()) {
                $this->guard->requireRole($actor, $invitation->invitedRole());
            }

            $invitation->fill([
                ...$grant->toArray(),
                'token_hash' => TenantInvitation::hashToken($token),
                'invited_by_user_id' => $actorUserId,
                'expires_at' => now()->addDays(max(1, (int) config('invitations.expires_in_days'))),
                'accepted_at' => null,
                'accepted_by_user_id' => null,
                'withdrawn_at' => null,
            ])->save();
            $this->audit('invitation.created', $invitation, $actorUserId);

            return $invitation;
        });

        return [$invitation, $token];
    }

    /** @throws TeamChangeRejectedException */
    public function withdraw(int $tenantId, int $actorUserId, int $invitationId): void
    {
        $this->transaction->run(function () use ($tenantId, $actorUserId, $invitationId): void {
            $actor = $this->guard->lockAsManager($tenantId, $actorUserId);
            $invitation = TenantInvitation::query()->where('tenant_id', $tenantId)->where('id', $invitationId)->firstOrFail();
            $this->guard->requireRole($actor, $invitation->invitedRole());
            if ($invitation->accepted_at !== null || $invitation->withdrawn_at !== null) {
                throw new TeamChangeRejectedException('This invitation was already accepted or withdrawn.');
            }

            $invitation->update(['withdrawn_at' => now()]);
            $this->audit('invitation.withdrawn', $invitation, $actorUserId);
        });
    }

    /**
     * Every check is made while the tenant is locked, so the answer is about this moment, not about when the link was opened.
     *
     * @throws InvitationUnusableException
     */
    public function accept(User $user, string $tokenHash): TenantMembership
    {
        $tenantId = TenantInvitation::query()->where('token_hash', $tokenHash)->value('tenant_id');
        if ($tenantId === null) {
            throw new InvitationUnusableException;
        }

        return $this->transaction->run(function () use ($user, $tokenHash, $tenantId): TenantMembership {
            $this->tenantLock->exclusive((int) $tenantId);

            $invitation = TenantInvitation::query()->where('tenant_id', $tenantId)->where('token_hash', $tokenHash)->first();
            if ($invitation === null || ! $this->isUsableBy($invitation, $user, $tokenHash)) {
                throw new InvitationUnusableException;
            }

            $membership = $this->memberships->add((int) $tenantId, (int) $user->id, $this->grantOf($invitation));
            $invitation->update(['accepted_at' => now(), 'accepted_by_user_id' => $user->id]);
            $this->audit('invitation.accepted', $invitation, (int) $user->id, ['membership_id' => (int) $membership->id]);

            return $membership;
        });
    }

    public static function normaliseEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    private function isUsableBy(TenantInvitation $invitation, User $user, string $tokenHash): bool
    {
        $tenantId = (int) $invitation->tenant_id;

        return hash_equals((string) $invitation->token_hash, $tokenHash)
            && $invitation->isPending()
            && $invitation->email === self::normaliseEmail((string) $user->email)
            && ! TenantMembership::query()->where('tenant_id', $tenantId)->where('user_id', $user->id)->exists()
            && $this->guard->mayManageRole($this->contexts->resolve($tenantId, (int) $invitation->invited_by_user_id), $invitation->invitedRole())
            && $this->guard->shopsExist($tenantId, $this->grantOf($invitation));
    }

    private function isMember(int $tenantId, string $email): bool
    {
        // The database compares more loosely than we do (accents, case), so the match is confirmed here.
        return User::query()
            ->where('email', $email)
            ->whereIn('id', TenantMembership::query()->where('tenant_id', $tenantId)->select('user_id'))
            ->get(['email'])
            ->contains(fn (User $user): bool => self::normaliseEmail((string) $user->email) === $email);
    }

    private function grantOf(TenantInvitation $invitation): AccessGrant
    {
        return AccessGrant::of($invitation->invitedRole(), ScopeType::from((string) $invitation->scope_type), $invitation->shop_ids);
    }

    /** @param  array<string, mixed>  $metadata */
    private function audit(string $event, TenantInvitation $invitation, int $actorUserId, array $metadata = []): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: (int) $invitation->tenant_id,
            event: $event,
            subjectType: 'invitation',
            subjectId: (int) $invitation->id,
            actorUserId: $actorUserId,
            metadata: [...$this->grantOf($invitation)->toArray(), ...$metadata],
        ));
    }
}
