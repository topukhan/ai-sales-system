<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Tenancy\MyBusinesses;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class HomeController extends Controller
{
    public function __construct(private readonly MyBusinesses $myBusinesses) {}

    /** Log-in and registration both end here, so this is where a visitor who came with an invitation continues. */
    public function __invoke(Request $request): View|RedirectResponse
    {
        if ($request->session()->has(InvitationAcceptController::SESSION_KEY)) {
            return redirect('/invitation');
        }

        $userId = (int) $request->user()->id;
        $businesses = $this->myBusinesses->of($userId);
        $active = $this->myBusinesses->active($userId, $request->session()->get('active_tenant_id'), $businesses);
        $request->session()->put('active_tenant_id', $active?->tenantId);

        return view('merchant.home', ['props' => [
            'businesses' => $businesses,
            'active' => $active === null ? null : [
                'id' => $active->tenantId, 'role' => $active->role->value, 'can_manage' => $active->isOwnerOrAdmin(),
            ],
            'shops' => $active === null ? [] : $this->myBusinesses->shops($active),
            // For the form that creates a business, so that a double click creates one.
            'submissionKey' => (string) Str::uuid(),
        ]]);
    }
}
