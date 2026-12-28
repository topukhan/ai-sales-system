<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class HomeController extends Controller
{
    /** Log-in and registration both end here, so this is where a visitor who came with an invitation continues. */
    public function __invoke(Request $request): View|RedirectResponse
    {
        return $request->session()->has(InvitationAcceptController::SESSION_KEY)
            ? redirect('/invitation')
            : view('merchant.home');
    }
}
