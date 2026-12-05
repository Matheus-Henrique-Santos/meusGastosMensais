<?php

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Ana Lima', 'email' => 'ana@example.com']);
});

it('renders the login page', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertViewIs('auth.login')
        ->assertSee(route('login.store'), escape: false)
        ->assertSee(route('register'), escape: false);
});

it('signs in with valid credentials, ignoring case and spaces in the e-mail', function () {
    $this->post(route('login.store'), ['login' => ' Ana@Example.com ', 'password' => 'password'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->user);
});

it('sends the user back to the page they asked for after signing in', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));

    $this->post(route('login.store'), ['login' => 'ana@example.com', 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
});

it('rejects a wrong password with a message that does not reveal whether the e-mail exists', function (string $email) {
    $this->from(route('login'))
        ->post(route('login.store'), ['login' => $email, 'password' => 'errada'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['login' => 'Usuário, e-mail ou senha incorretos.']);

    $this->assertGuest();
})->with(['existing account' => 'ana@example.com', 'unknown account' => 'ninguem@example.com']);

it('validates the login form', function (array $payload, string $field) {
    $this->post(route('login.store'), $payload)->assertSessionHasErrors($field);

    $this->assertGuest();
})->with([
    'missing login' => [['password' => 'password'], 'login'],
    'login too long' => [['login' => str_repeat('a', 256), 'password' => 'password'], 'login'],
    'missing password' => [['login' => 'ana@example.com'], 'password'],
]);

it('locks the e-mail out after too many failed attempts, even with the right password', function () {
    foreach (range(1, LoginRequest::MAX_ATTEMPTS) as $attempt) {
        $this->post(route('login.store'), ['login' => 'ana@example.com', 'password' => 'errada']);
    }

    $this->post(route('login.store'), ['login' => 'ana@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('login');

    $this->assertGuest();
    expect(session('errors')->first('login'))->toContain('Muitas tentativas');
});

it('signs in with the user name instead of the e-mail, ignoring case', function () {
    $this->user->forceFill(['username' => 'AnaLima'])->save();

    $this->post(route('login.store'), ['login' => ' analima ', 'password' => 'password'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->user);
});

it('gives the same generic error for an unknown user name', function () {
    $this->post(route('login.store'), ['login' => 'ninguem', 'password' => 'password'])
        ->assertSessionHasErrors(['login' => 'Usuário, e-mail ou senha incorretos.']);

    $this->assertGuest();
});

it('keeps user names unique without regard to case', function () {
    $this->user->forceFill(['username' => 'AnaLima'])->save();

    expect(fn () => User::factory()->create()->forceFill(['username' => 'analima'])->save())
        ->toThrow(UniqueConstraintViolationException::class);
});

it('signs out and invalidates the session', function () {
    $this->actingAs($this->user)
        ->post(route('logout'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('does not sign out through a GET request', function () {
    $this->actingAs($this->user)->get('/sair')->assertMethodNotAllowed();

    $this->assertAuthenticatedAs($this->user);
});

it('keeps guests out of the app', function (string $uri) {
    $this->get($uri)->assertRedirect();
    $this->followingRedirects()->get($uri)->assertViewIs('auth.login');
})->with(['/', '/painel']);

it('keeps signed in users out of the guest pages', function (string $route) {
    $this->actingAs($this->user)->get(route($route))->assertRedirect(route('dashboard'));
})->with(['login', 'register']);

it('greets the signed in user on the dashboard', function () {
    $this->actingAs($this->user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Olá, Ana')
        ->assertSee('ana@example.com')
        ->assertSee(route('logout'), escape: false);
});
