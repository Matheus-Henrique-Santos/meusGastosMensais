<?php

use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoFinances;
use Database\Seeders\DevUserSeeder;

function devUsers(): int
{
    return User::query()->whereRaw('lower(username) = ?', ['matheus'])->count();
}

afterEach(function () {
    app()['env'] = 'testing';
    config(['app.dev_seed_user' => false]);
});

it('creates the development login with the demo books in the local environment, once', function () {
    app()['env'] = 'local';

    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(devUsers())->toBe(1);

    $user = User::query()->where('username', DevUserSeeder::USERNAME)->sole();

    expect($user->accounts()->count())->toBe(4)
        ->and(Transaction::query()->whereIn('account_id', $user->accounts()->select('id'))->count())->toBe(19)
        ->and($user->email_verified_at)->not->toBeNull();

    // Back to "testing" so the CSRF check is skipped as in every other feature test.
    app()['env'] = 'testing';

    $this->post(route('login.store'), ['login' => 'Matheus', 'password' => '123'])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('does not create the development login in production, even when asked to', function () {
    app()['env'] = 'production';
    config(['app.dev_seed_user' => true]);

    (new DevUserSeeder)->run(app(DemoFinances::class));

    expect(DevUserSeeder::shouldRun())->toBeFalse()
        ->and(devUsers())->toBe(0);
});

it('only creates it outside the local environment when DEV_SEED_USER is on', function () {
    $this->seed(DatabaseSeeder::class);

    expect(devUsers())->toBe(0);

    config(['app.dev_seed_user' => true]);
    $this->seed(DatabaseSeeder::class);

    expect(devUsers())->toBe(1);
});

it('restores the password "123" when it was changed', function () {
    config(['app.dev_seed_user' => true]);
    $this->seed(DatabaseSeeder::class);

    User::query()->where('username', 'Matheus')->sole()->forceFill(['password' => 'outra-senha-1'])->save();

    $this->seed(DatabaseSeeder::class);

    $this->post(route('login.store'), ['login' => 'matheus', 'password' => '123'])
        ->assertRedirect(route('dashboard'));
});

it('still applies the password rules of the sign up form to everyone else', function () {
    $this->post(route('register.store'), [
        'name' => 'Outra Pessoa',
        'email' => 'outra@example.com',
        'password' => '123',
        'password_confirmation' => '123',
    ])->assertSessionHasErrors('password');
});
