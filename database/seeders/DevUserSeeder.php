<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * The development login: user "Matheus", password "123", with the demo books.
 *
 * Runs only in the local environment (or with DEV_SEED_USER=true) and never in
 * production. It is created here, directly, because "123" would never pass the
 * password rules of the sign up form, which still apply to everyone else.
 * Safe to run more than once.
 */
class DevUserSeeder extends Seeder
{
    public const USERNAME = 'Matheus';

    public const PASSWORD = '123';

    public const EMAIL = 'matheus@meusgastos.test';

    public static function shouldRun(): bool
    {
        if (app()->isProduction()) {
            return false;
        }

        return app()->environment('local') || config('app.dev_seed_user') === true;
    }

    public function run(DemoFinances $demo): void
    {
        if (! self::shouldRun()) {
            return;
        }

        $user = User::query()->whereRaw('lower(username) = ?', [mb_strtolower(self::USERNAME)])->first()
            ?? new User;

        $user->forceFill([
            'name' => $user->exists ? $user->name : self::USERNAME,
            'username' => self::USERNAME,
            'email' => $user->exists ? $user->email : self::EMAIL,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);

        // Re-hashing on every run would rewrite the row for nothing.
        if (! $user->exists || ! Hash::check(self::PASSWORD, $user->password)) {
            $user->password = Hash::make(self::PASSWORD);
        }

        $user->save();

        $demo->seed($user);
    }
}
