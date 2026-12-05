<?php

use App\Api\IssueApiToken;
use App\Enums\ApiAbility;
use App\Livewire\Profile\ApiTokens;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    $this->user = User::factory()->create();
});

it('sends guests to the login page', function () {
    $this->get(route('profile.tokens'))->assertRedirect(route('login'));
});

it('creates a token whose secret is shown once and stored only as a hash', function () {
    $this->actingAs($this->user)->get(route('profile.tokens'))->assertOk()->assertSee('Nenhum token ainda');

    $component = Livewire::actingAs($this->user)->test(ApiTokens::class)
        ->set('name', ' Planilha ')
        ->set('abilities', ['transactions:read', 'accounts:read'])
        ->set('expiresInDays', '30')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Token "Planilha" criado. Copie agora: ele não será exibido de novo.');

    $plain = $component->get('plainToken');
    // "<id>|mg_<secret>": the prefix lets secret scanners spot a leaked token.
    expect($plain)->toMatch('/^\d+\|mg_\w+$/');
    [, $secret] = explode('|', (string) $plain, 2);

    $token = PersonalAccessToken::query()->sole();
    expect($token->name)->toBe('Planilha')
        ->and($token->abilities)->toBe(['transactions:read', 'accounts:read'])
        ->and($token->token)->toBe(hash('sha256', $secret))
        ->and($token->expires_at?->toDateString())->toBe('2027-01-14');

    $component->assertSee($plain)
        ->call('dismissToken')
        ->assertDontSee($secret)
        ->assertSee('Planilha')
        ->assertSee('Ler lançamentos e categorias')
        ->assertSee('vale até 14/01/2027');
});

it('requires a name and known abilities, and never issues the wildcard', function (array $abilities, string $error) {
    Livewire::actingAs($this->user)->test(ApiTokens::class)
        ->set('name', 'Script')
        ->set('abilities', $abilities)
        ->call('create')
        ->assertHasErrors($error);

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'none' => [[], 'abilities'],
    'unknown' => [['accounts:delete'], 'abilities.0'],
    'wildcard' => [['*'], 'abilities.0'],
]);

it('creates tokens without expiry when asked', function () {
    Livewire::actingAs($this->user)->test(ApiTokens::class)
        ->set('name', 'Backup')
        ->set('abilities', ['budgets:read'])
        ->set('expiresInDays', '')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSee('não expira');

    expect(PersonalAccessToken::query()->sole()->expires_at)->toBeNull();
});

it('revokes only the person\'s own tokens', function () {
    $mine = app(IssueApiToken::class)->handle($this->user, 'Meu', [ApiAbility::AccountsRead], 90);
    $theirs = app(IssueApiToken::class)->handle(User::factory()->create(), 'Alheio', [ApiAbility::AccountsRead], 90);

    Livewire::actingAs($this->user)->test(ApiTokens::class)
        ->assertDontSee('Alheio')
        ->call('revoke', $theirs->accessToken->id)
        ->assertNotFound();

    Livewire::actingAs($this->user)->test(ApiTokens::class)
        ->call('revoke', $mine->accessToken->id)
        ->assertSet('notice', 'Token "Meu" revogado. Chamadas com ele passam a receber 401.');

    expect(PersonalAccessToken::query()->pluck('name')->all())->toBe(['Alheio']);
});

it('refuses odd expiries and empty abilities at the action level too', function () {
    $issue = app(IssueApiToken::class);

    expect(fn () => $issue->handle($this->user, 'X', [ApiAbility::AccountsRead], 7))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $issue->handle($this->user, 'X', [], 30))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $issue->handle($this->user, '  ', [ApiAbility::AccountsRead], 30))->toThrow(InvalidArgumentException::class);
});
