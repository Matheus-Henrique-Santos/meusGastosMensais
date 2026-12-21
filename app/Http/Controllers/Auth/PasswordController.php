<?php

namespace App\Http\Controllers\Auth;

use App\Actions\ChangePassword;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Whoever is signed in changes their own password.
 */
class PasswordController extends Controller
{
    public function edit(): View
    {
        return view('auth.change-password');
    }

    public function update(ChangePasswordRequest $request, ChangePassword $changePassword): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $changePassword->handle($user, $request->string('password')->toString());

        // This browser stays in, with a new session id; the others do not. "Keep me connected"
        // needs a new cookie, since the old one stopped working with the old password.
        $guard = Auth::guard('web');

        $request->cookies->has($guard->getRecallerName())
            ? $guard->login($user, remember: true)
            : $request->session()->regenerate();

        return to_route('account.password.edit')
            ->with('status', 'Senha alterada. Os outros aparelhos em que você tinha entrado foram desconectados.');
    }
}
