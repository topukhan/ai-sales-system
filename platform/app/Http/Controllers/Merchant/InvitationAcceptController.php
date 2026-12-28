<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Tenancy\InvitationService;
use App\Domain\Tenancy\Exceptions\InvitationUnusableException;
use App\Domain\Tenancy\Models\TenantInvitation;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The link carries the token after a #, which only the page can read. The page posts it once, in the request body, and
 * its hash waits in the session while the visitor logs in or registers. No step says whether the token is valid.
 * An empty token means "not now".
 */
final class InvitationAcceptController extends Controller
{
    public const SESSION_KEY = 'opened_invitation_hash';

    public function __construct(private readonly InvitationService $invitations) {}

    public function show(Request $request): View
    {
        return view('merchant.invitation', ['isOpened' => $request->session()->has(self::SESSION_KEY)]);
    }

    public function open(Request $request): RedirectResponse
    {
        // Not a validation rule: a failed rule would keep the token in the session as old input.
        $token = $request->input('token');
        if (! is_string($token) || trim($token) === '') {
            $request->session()->forget(self::SESSION_KEY);

            return redirect('/');
        }

        $request->session()->put(self::SESSION_KEY, TenantInvitation::hashToken(trim($token)));

        return redirect('/invitation');
    }

    public function accept(Request $request): JsonResponse|RedirectResponse|Response
    {
        try {
            $membership = $this->invitations->accept($request->user(), (string) $request->session()->get(self::SESSION_KEY));
        } catch (InvitationUnusableException $e) {
            $request->session()->forget(self::SESSION_KEY);

            return $request->expectsJson()
                ? response()->json(['error' => $e->getMessage()], 422)
                : response()->view('merchant.invitation', ['isOpened' => false, 'error' => $e->getMessage()], 422);
        }

        $request->session()->forget(self::SESSION_KEY);
        $request->session()->regenerate();
        $request->session()->put('active_tenant_id', (int) $membership->tenant_id);

        return $request->expectsJson()
            ? response()->json(['tenant_id' => (int) $membership->tenant_id, 'role' => $membership->role])
            : redirect('/');
    }
}
