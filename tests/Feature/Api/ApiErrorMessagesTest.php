<?php

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config(['app.debug' => false]);
    $user = User::factory()->create();
    $this->token = fn (array $abilities): string => $user->createToken('Teste', $abilities)->plainTextToken;
});

it('answers in Portuguese, exactly as the contract shows', function (int $status, string $documented, Closure $request) {
    $spec = json_decode((string) file_get_contents(base_path('docs/openapi.json')), true, flags: JSON_THROW_ON_ERROR);

    $request->call($this)
        ->assertStatus($status)
        ->assertExactJson($spec['components']['responses'][$documented]['content']['application/json']['example']);
})->with([
    'no token' => [401, 'Unauthorized', fn () => $this->getJson('/api/v1/accounts')],
    'token without the ability' => [403, 'Forbidden', fn () => $this->withToken(($this->token)([]))->getJson('/api/v1/accounts')],
    'unknown record' => [404, 'NotFound', fn () => $this->withToken(($this->token)(['*']))->getJson('/api/v1/accounts/999999')],
    'too many requests' => [429, 'TooManyRequests', function () {
        RateLimiter::for('api', fn () => Limit::perMinute(1)->by('teste'));
        $this->withToken(($this->token)(['*']))->getJson('/api/v1/accounts')->assertOk();

        return $this->getJson('/api/v1/accounts');
    }],
]);

it('answers in Portuguese the errors that are not in the contract', function () {
    Route::get('/api/teste/falha', fn () => throw new RuntimeException('detalhe interno'));

    $this->getJson('/api/v1/nao-existe')->assertNotFound()->assertExactJson(['message' => 'Endereço não encontrado.']);
    $this->putJson('/api/v1/accounts')->assertMethodNotAllowed()->assertExactJson(['message' => 'Método não permitido neste endereço.']);
    $this->getJson('/api/teste/falha')->assertServerError()->assertExactJson(['message' => 'Erro interno. Tente de novo em alguns minutos.']);
});

it('never names the model of a missing record, not even in debug mode', function () {
    config(['app.debug' => true]);

    $this->withToken(($this->token)(['*']))->getJson('/api/v1/accounts/999999')
        ->assertNotFound()
        ->assertJsonPath('message', 'Registro não encontrado.');
});

it('keeps the messages written by the app', function () {
    Route::get('/api/teste/conflito', fn () => abort(409, 'O pedido já foi recebido.'));

    $this->getJson('/api/teste/conflito')->assertConflict()->assertExactJson(['message' => 'O pedido já foi recebido.']);
});
