<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Jobs\SendPasswordResetLink;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class ForgotPasswordController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /** The answer never tells whether the e-mail has an account. */
    public function store(ForgotPasswordRequest $request): RedirectResponse
    {
        SendPasswordResetLink::dispatch($request->string('email')->toString());

        return to_route('password.request')
            ->with('status', 'Se houver uma conta com este e-mail, o link para criar uma nova senha chega em instantes. Confira também o spam.');
    }
}
