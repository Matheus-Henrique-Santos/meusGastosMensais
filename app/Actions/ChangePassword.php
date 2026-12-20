<?php

namespace App\Actions;

use App\Models\User;
use App\Notifications\PasswordChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Puts a new password in place and ends what was opened with the old one: "keep me
 * connected" cookies here, open sessions in the next request of each one (the
 * AuthenticateSession middleware compares the password hash), and reset links still
 * waiting in an inbox.
 *
 * API tokens stay: they belong to the person's own scripts, which would stop for a routine
 * change. They are revoked one by one on the tokens page, and the e-mail says so.
 */
final class ChangePassword
{
    public function handle(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            Password::deleteToken($user);
        });

        $user->notify(new PasswordChanged);
    }
}
