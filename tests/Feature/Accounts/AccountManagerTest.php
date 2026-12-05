<?php

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Livewire\Accounts\AccountManager;
use App\Models\Account;
use App\Models\CreditCardInvoice;
use App\Models\ImportBatch;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('sends guests to the login page', function () {
    $this->get(route('accounts.index'))->assertRedirect(route('login'));
});

it('lists only the signed in user accounts', function () {
    Account::factory()->for($this->user)->create(['name' => 'Minha conta', 'opening_balance' => Money::parse('1.500,00')]);
    Account::factory()->create(['name' => 'Conta de outra pessoa']);

    $this->actingAs($this->user)->get(route('accounts.index'))
        ->assertOk()
        ->assertSeeLivewire(AccountManager::class)
        ->assertSee('Minha conta')
        ->assertSee('R$ 1.500,00')
        ->assertDontSee('Conta de outra pessoa');
});

it('creates an account with the opening balance in cents', function (string $typed, int $cents) {
    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('create')
        ->assertSet('showModal', true)
        ->set('form.name', '  Nubank ')
        ->set('form.type', 'checking')
        ->set('form.openingBalance', $typed)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertSet('notice', 'Conta "Nubank" criada.')
        ->assertSee('Nubank');

    $account = Account::sole();

    expect($account->user_id)->toBe($this->user->id)
        ->and($account->name)->toBe('Nubank')
        ->and($account->type)->toBe(AccountType::Checking)
        ->and($account->opening_balance->cents)->toBe($cents);
})->with([
    'thousands' => ['1.234,56', 123456],
    'overdrawn' => ['-250,00', -25000],
    'zero' => ['0', 0],
]);

it('validates the account form', function (array $input, string $field) {
    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('create')
        ->set(array_merge(['form.name' => 'Inter', 'form.type' => 'savings', 'form.openingBalance' => '10,00'], $input))
        ->call('save')
        ->assertHasErrors($field)
        ->assertSet('showModal', true);

    expect(Account::count())->toBe(0);
})->with([
    'missing name' => [['form.name' => '   '], 'form.name'],
    'long name' => [['form.name' => str_repeat('a', 61)], 'form.name'],
    'unknown type' => [['form.type' => 'bitcoin'], 'form.type'],
    'not an amount' => [['form.openingBalance' => '12,345'], 'form.openingBalance'],
]);

it('does not allow two accounts with the same name for one user, but other users may reuse it', function () {
    Account::factory()->for($this->user)->create(['name' => 'Carteira']);
    Account::factory()->create(['name' => 'Inter']);

    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('create')
        ->set(['form.name' => 'Carteira', 'form.type' => 'wallet', 'form.openingBalance' => '0'])
        ->call('save')
        ->assertHasErrors(['form.name' => 'unique'])
        ->set('form.name', 'Inter')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->user->accounts()->pluck('name')->sort()->values()->all())->toBe(['Carteira', 'Inter']);
});

it('edits an account keeping its own name valid', function () {
    $account = Account::factory()->for($this->user)->create(['name' => 'Itaú', 'opening_balance' => Money::parse('10,00')]);

    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('edit', $account->id)
        ->assertSet('form.name', 'Itaú')
        ->assertSet('form.openingBalance', '10,00')
        ->set('form.type', 'savings')
        ->call('save')
        ->assertHasNoErrors();

    expect($account->fresh()->type)->toBe(AccountType::Savings);
});

it('archives an account out of the list and brings it back', function () {
    $account = Account::factory()->for($this->user)->create(['name' => 'Conta antiga']);

    $component = Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('archive', $account->id)
        ->assertSet('notice', 'Conta "Conta antiga" arquivada. Ela continua no histórico.')
        ->assertViewHas('accounts', fn ($accounts) => $accounts->isEmpty())
        ->assertSee('Mostrar arquivadas (1)');

    expect($account->fresh()->isArchived())->toBeTrue();

    $component->set('showArchived', true)
        ->assertViewHas('accounts', fn ($accounts) => $accounts->pluck('id')->all() === [$account->id])
        ->call('restore', $account->id);

    expect($account->fresh()->isArchived())->toBeFalse();
});

it('deletes an account', function () {
    $account = Account::factory()->for($this->user)->create();

    Livewire::actingAs($this->user)->test(AccountManager::class)->call('delete', $account->id);

    expect(Account::count())->toBe(0);
});

it('answers 404 for accounts of another user, whatever the action', function (string $action) {
    $foreign = Account::factory()->create(['name' => 'Alheia']);

    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call($action, $foreign->id)
        ->assertNotFound();

    expect($foreign->fresh())->name->toBe('Alheia')->archived_at->toBeNull();
})->with(['edit', 'archive', 'restore', 'delete']);

it('deletes a card whose only purchase was removed, with its empty invoices and import history', function () {
    $card = Account::factory()->for($this->user)->creditCard()->create();
    $purchase = app(Ledger::class)->save($this->user, new Entry(TransactionType::Expense, Money::parse('10,00'), CarbonImmutable::today(), 'Café', $card->id));
    $purchase->delete();
    ImportBatch::query()->forceCreate(['user_id' => $this->user->id, 'account_id' => $card->id, 'filename' => 'vazio.ofx', 'format' => 'ofx', 'lines_count' => 0]);

    expect(CreditCardInvoice::query()->where('account_id', $card->id)->exists())->toBeTrue();

    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('delete', $card->id)
        ->assertSet('problem', null);

    expect(Account::query()->whereKey($card->id)->exists())->toBeFalse()
        ->and(CreditCardInvoice::query()->where('account_id', $card->id)->exists())->toBeFalse();
});

it('refuses amounts above the per entry cap in the forms', function () {
    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('create')
        ->set('form.name', 'Gigante')
        ->set('form.openingBalance', '9.000.000.000.000.000,00')
        ->call('save')
        ->assertHasErrors('form.openingBalance');

    expect(Account::count())->toBe(0);
});
