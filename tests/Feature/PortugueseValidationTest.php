<?php

use App\Api\IssueApiToken;
use App\Enums\ApiAbility;
use App\Livewire\Goals\GoalManager;
use App\Livewire\Recurring\RecurringManager;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('shows the length limit of the forms in Portuguese', function () {
    Livewire::actingAs($this->user)->test(GoalManager::class)
        ->call('create')
        ->set('form.name', str_repeat('a', 81))
        ->call('save')
        ->assertSee('O campo nome pode ter no máximo 80 caracteres.');

    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('create')
        ->set('form.description', str_repeat('a', 141))
        ->call('save')
        ->assertSee('O campo descrição pode ter no máximo 140 caracteres.');
});

it('answers the API errors in Portuguese', function (array $payload, string $field, string $message) {
    $token = app(IssueApiToken::class)->handle($this->user, 'Script', [ApiAbility::TransactionsWrite], 30)->plainTextToken;

    $errors = $this->withToken($token)->postJson('/api/v1/transactions', $payload)->assertUnprocessable()->json('errors');

    expect($errors[$field])->toBe([$message]);
})->with([
    'missing field' => [[], 'occurred_on', 'Informe o campo data.'],
    'unknown type' => [['type' => 'gift'], 'type', 'O valor escolhido para tipo é inválido.'],
    'zero amount' => [['amount' => 0], 'amount', 'O campo valor deve ser pelo menos 1.'],
    'wrong date format' => [['occurred_on' => '15/12/2026'], 'occurred_on', 'O campo data deve estar no formato Y-m-d.'],
    'date before 1970' => [['occurred_on' => '1969-12-31'], 'occurred_on', 'O campo data deve ser uma data a partir de 1970-01-01.'],
    'transfer without destination' => [['type' => 'transfer'], 'to_account_id', 'Informe o campo conta de destino quando o campo tipo for transfer.'],
    'transfer with category' => [['type' => 'transfer', 'category_id' => 1], 'category_id', 'O campo categoria não pode ser enviado quando o campo tipo for transfer.'],
    'invoice outside a transfer' => [['type' => 'expense', 'invoice_id' => 1], 'invoice_id', 'O campo fatura só pode ser enviado quando o campo tipo for transfer.'],
]);

it('counts the other errors of an API answer in Portuguese', function () {
    $token = app(IssueApiToken::class)->handle($this->user, 'Script', [ApiAbility::TransactionsWrite], 30)->plainTextToken;

    $this->withToken($token)->postJson('/api/v1/transactions', [])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Informe o campo tipo. (e mais 4 erros)');
});

it('has a Portuguese message for every validation rule used in the app', function () {
    $code = collect(File::allFiles(app_path()))->map(fn ($file) => $file->getContents())->implode("\n");

    $missing = collect(Lang::get('validation', [], 'en'))->keys()
        ->filter(fn (string $rule) => preg_match("/'".preg_quote($rule, '/')."(:[^']*)?'|Rule::".str($rule)->camel()."\(/", $code) === 1)
        ->reject(fn (string $rule) => Lang::hasForLocale("validation.{$rule}", 'pt_BR'))
        ->values()->all();

    expect($missing)->toBe([]);
});
