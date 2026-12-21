<?php

use App\Livewire\Imports\ImportStatement;
use App\Livewire\Profile\ApiTokens;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
});

it('forgets the error of an edited field and keeps the others until the form is sent', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set(['form.description' => '  ', 'form.amount' => 'dez reais', 'form.accountId' => (string) $this->account->id])
        ->call('save')
        ->assertHasErrors(['form.description', 'form.amount'])
        ->set('form.amount', '10,00')
        ->assertHasNoErrors('form.amount')
        ->assertHasErrors('form.description')
        // Another request of the page does not bring the corrected message back.
        ->call('$refresh')
        ->assertHasNoErrors('form.amount')
        ->assertHasErrors('form.description');
});

it('shows the message again when the edited value is still wrong on send', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set(['form.description' => 'Mercado', 'form.amount' => 'dez reais', 'form.accountId' => (string) $this->account->id])
        ->call('save')
        ->assertHasErrors('form.amount')
        ->set('form.amount', 'onze reais')
        ->assertHasNoErrors('form.amount')
        ->call('save')
        ->assertHasErrors('form.amount');
});

it('forgets the errors of the items of an edited list', function () {
    Livewire::actingAs($this->user)->test(ApiTokens::class)
        ->set('name', 'Planilha')
        ->set('abilities', ['nao-existe'])
        ->call('create')
        ->assertHasErrors('abilities.0')
        ->set('abilities', ['transactions:read'])
        ->assertHasNoErrors(['abilities', 'abilities.0']);
});

it('forgets the error of a column of the statement once it is chosen again', function () {
    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n01/12/2026;Mercado;-10,00"))
        ->assertSet('step', 'mapping')
        ->set('amountColumn', '0')
        ->call('analyze')
        ->assertHasErrors('amountColumn')
        ->set('amountColumn', '2')
        ->assertHasNoErrors('amountColumn')
        // Another change on the same step does not bring it back.
        ->set('hasHeader', false)
        ->assertHasNoErrors('amountColumn');
});
