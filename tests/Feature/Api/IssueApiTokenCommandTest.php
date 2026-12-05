<?php

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    $this->user = User::factory()->create(['email' => 'ana@example.com']);
});

it('creates a token and prints only the secret with --plain', function () {
    $this->artisan('api:token', ['email' => 'ana@example.com', '--ability' => ['accounts:read', 'budgets:read'], '--name' => 'Smoke', '--days' => 30, '--plain' => true])
        ->expectsOutputToContain('|mg_')
        ->doesntExpectOutputToContain('Guarde-o')
        ->assertSuccessful();

    $token = PersonalAccessToken::query()->sole();

    expect($token->name)->toBe('Smoke')
        ->and($token->abilities)->toBe(['accounts:read', 'budgets:read'])
        ->and($token->tokenable_id)->toBe($this->user->id)
        ->and($token->expires_at?->isSameDay(now()->addDays(30)))->toBeTrue();
});

it('refuses unknown e-mails', function () {
    $this->artisan('api:token', ['email' => 'ninguem@example.com', '--ability' => ['accounts:read']])
        ->expectsOutputToContain('Nenhuma conta')
        ->assertFailed();

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('refuses missing, unknown or wildcard abilities and odd expiries', function (array $options) {
    $this->artisan('api:token', ['email' => 'ana@example.com', ...$options])->assertExitCode(2);

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'none' => [['--ability' => []]],
    'unknown' => [['--ability' => ['accounts:delete']]],
    'wildcard' => [['--ability' => ['*']]],
    'odd expiry' => [['--ability' => ['accounts:read'], '--days' => 7]],
]);
