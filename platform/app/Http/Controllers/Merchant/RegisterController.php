<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Creates the person only. A new account belongs to no tenant. */
final class RegisterController extends Controller
{
    public function create(): View
    {
        return view('auth.register', ['props' => ['accountOnly' => true]]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        // No unique:users rule: its error reveals whether an email is registered.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $email = Str::lower(trim($data['email']));

        if (User::query()->where('email', $email)->exists()) {
            Hash::make($data['password']); // Keep timing close to the create path.

            return $this->genericReply($request);
        }

        try {
            $user = User::query()->create(['name' => $data['name'], 'email' => $email, 'password' => $data['password']]);
        } catch (UniqueConstraintViolationException) {
            // Lost a registration race on the unique email index: same generic reply.
            return $this->genericReply($request);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/');
    }

    private function genericReply(Request $request): JsonResponse|RedirectResponse
    {
        $message = 'We could not complete registration with those details. If you already have an account, sign in instead.';

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'redirect' => '/login'])
            : redirect('/login')->with('status', $message);
    }
}
