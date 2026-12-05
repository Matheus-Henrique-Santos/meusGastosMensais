<?php

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;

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
    $this->post(route('login.store'), ['email' => ' Ana@Example.com ', 'password' => 'password'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->user);
});

it('sends the user back to the page they asked for after signing in', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => 'ana@example.com', 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
});

it('rejects a wrong password with a message that does not reveal whether the e-mail exists', function (string $email) {
    $this->from(route('login'))
        ->post(route('login.store'), ['email' => $email, 'password' => 'errada'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'E-mail ou senha incorretos.']);

    $this->assertGuest();
})->with(['existing account' => 'ana@example.com', 'unknown account' => 'ninguem@example.com']);

it('validates the login form', function (array $payload, string $field) {
    $this->post(route('login.store'), $payload)->assertSessionHasErrors($field);

    $this->assertGuest();
})->with([
    'missing e-mail' => [['password' => 'password'], 'email'],
    'invalid e-mail' => [['email' => 'ana@', 'password' => 'password'], 'email'],
    'missing password' => [['email' => 'ana@example.com'], 'password'],
]);

it('locks the e-mail out after too many failed attempts, even with the right password', function () {
    foreach (range(1, LoginRequest::MAX_ATTEMPTS) as $attempt) {
        $this->post(route('login.store'), ['email' => 'ana@example.com', 'password' => 'errada']);
    }

    $this->post(route('login.store'), ['email' => 'ana@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(session('errors')->first('email'))->toContain('Muitas tentativas');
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
