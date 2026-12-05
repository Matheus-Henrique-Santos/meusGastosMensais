<?php

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;

function registration(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ana Lima',
        'email' => 'ana@example.com',
        'password' => 'senha-forte-123',
        'password_confirmation' => 'senha-forte-123',
    ], $overrides);
}

it('renders the sign up page', function () {
    $this->get(route('register'))
        ->assertOk()
        ->assertViewIs('auth.register')
        ->assertSee(route('register.store'), escape: false);
});

it('creates the account with a hashed password and signs the user in', function () {
    Event::fake([Registered::class]);

    $this->post(route('register.store'), registration(['name' => '  Ana Lima ', 'email' => ' ANA@Example.com']))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status');

    $user = User::sole();

    expect($user->name)->toBe('Ana Lima')
        ->and($user->email)->toBe('ana@example.com')
        ->and($user->password)->not->toBe('senha-forte-123')
        ->and(Hash::check('senha-forte-123', $user->password))->toBeTrue();

    $this->assertAuthenticatedAs($user);
    Event::assertDispatched(Registered::class, fn (Registered $event) => $event->user->is($user));
});

it('ignores fields that are not part of the form', function () {
    $this->post(route('register.store'), registration(['email_verified_at' => now()->toDateTimeString(), 'id' => 999]))
        ->assertSessionHasNoErrors();

    expect(User::sole())
        ->email_verified_at->toBeNull()
        ->id->not->toBe(999);
});

it('rejects invalid sign ups without creating anything', function (array $overrides, string $field) {
    $this->from(route('register'))
        ->post(route('register.store'), registration($overrides))
        ->assertRedirect(route('register'))
        ->assertSessionHasErrors($field);

    expect(User::count())->toBe(0);
    $this->assertGuest();
})->with([
    'missing name' => [['name' => ''], 'name'],
    'blank name' => [['name' => '   '], 'name'],
    'invalid e-mail' => [['email' => 'ana@'], 'email'],
    'short password' => [['password' => 'curta12', 'password_confirmation' => 'curta12'], 'password'],
    'password without numbers' => [['password' => 'somenteletras', 'password_confirmation' => 'somenteletras'], 'password'],
    'password without letters' => [['password' => '1234567890', 'password_confirmation' => '1234567890'], 'password'],
    'password longer than bcrypt accepts' => [['password' => str_repeat('a1', 37), 'password_confirmation' => str_repeat('a1', 37)], 'password'],
    'password mismatch' => [['password_confirmation' => 'outra-senha-123'], 'password'],
]);

it('explains the password rules in Portuguese', function (string $password, string $message) {
    $this->post(route('register.store'), registration(['password' => $password, 'password_confirmation' => $password]))
        ->assertSessionHasErrors(['password' => $message]);
})->with([
    ['curta12', 'A senha precisa ter pelo menos 8 caracteres.'],
    ['somenteletras', 'A senha precisa ter pelo menos um número.'],
    ['1234567890', 'A senha precisa ter pelo menos uma letra.'],
]);

it('rejects an e-mail that is already registered, whatever its case', function () {
    User::factory()->create(['email' => 'ana@example.com']);

    $this->post(route('register.store'), registration(['email' => ' ANA@example.com ']))
        ->assertSessionHasErrors(['email' => 'Já existe uma conta com este e-mail.']);

    expect(User::count())->toBe(1);
});

it('throttles repeated sign ups from the same visitor', function () {
    foreach (range(1, 3) as $attempt) {
        $this->post(route('register.store'), registration(['email' => "ana{$attempt}@example.com"]));
        auth()->logout();
    }

    $this->post(route('register.store'), registration(['email' => 'ana4@example.com']))->assertTooManyRequests();

    expect(User::count())->toBe(3);
});
