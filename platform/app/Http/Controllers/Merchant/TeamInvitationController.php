<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Tenancy\InvitationMailer;
use App\Application\Tenancy\InvitationService;
use App\Domain\Tenancy\Access\AccessGrant;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Enums\Role;
use App\Domain\Tenancy\Enums\ScopeType;
use App\Domain\Tenancy\Exceptions\TeamChangeRejectedException;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class TeamInvitationController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly InvitationService $invitations,
        private readonly InvitationMailer $mailer,
    ) {}

    public function index(): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        return response()->json([
            'data' => TenantInvitation::query()->where('tenant_id', $tenant->tenantId)->orderByDesc('id')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        $data = $request->validate([
            'user_id' => ['prohibited'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::enum(Role::class)],
            'scope_type' => ['required', Rule::enum(ScopeType::class)],
            'shop_ids' => ['array'],
            'shop_ids.*' => ['integer', 'min:1'],
        ]);

        try {
            $grant = AccessGrant::of(Role::from($data['role']), ScopeType::from($data['scope_type']), $data['shop_ids'] ?? []);
            [$invitation, $token] = $this->invitations->invite($tenant->tenantId, $tenant->userId, $data['email'], $grant);
        } catch (TeamChangeRejectedException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $link = $this->mailer->link($token);
        $emailSent = $this->mailer->send($invitation, $link);

        // The only time the link is shown. It cannot be read again, only replaced by a new invitation.
        return response()
            ->json([...$invitation->withoutRelations()->toArray(), 'email_sent' => $emailSent, 'link' => $link], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function destroy(int $invitation): JsonResponse
    {
        $tenant = $this->contextStore->requireTenant();
        Gate::authorize(Permission::ManageTeamMembership->value);

        try {
            $this->invitations->withdraw($tenant->tenantId, $tenant->userId, $invitation);
        } catch (TeamChangeRejectedException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(null, 204);
    }
}
