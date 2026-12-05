<?php

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Livewire\Accounts\AccountManager;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));

    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente', 'opening_balance' => Money::parse('100,00')]);
    $this->savings = Account::factory()->for($this->user)->create(['name' => 'Poupança']);
    $this->housing = Category::factory()->for($this->user)->create(['name' => 'Moradia', 'kind' => CategoryKind::Expense]);
    $this->rent = Category::factory()->childOf($this->housing)->create(['name' => 'Aluguel']);
    $this->salary = Category::factory()->for($this->user)->income()->create(['name' => 'Salário']);

    $ledger = app(Ledger::class);
    $record = fn (TransactionType $type, string $amount, string $date, string $description, array $extra = []) => $ledger->save($this->user, new Entry(...array_merge([
        'type' => $type,
        'amount' => Money::parse($amount),
        'occurredOn' => CarbonImmutable::parse($date),
        'description' => $description,
        'accountId' => $this->checking->id,
    ], $extra)));

    $record(TransactionType::Income, '5.000,00', '2026-12-05', 'Salário dezembro', ['categoryId' => $this->salary->id]);
    $record(TransactionType::Expense, '1.800,00', '2026-12-10', 'Aluguel dezembro', ['categoryId' => $this->rent->id]);
    $record(TransactionType::Expense, '120,00', '2026-12-20', 'Conta de luz', ['categoryId' => $this->housing->id, 'paid' => false]);
    $record(TransactionType::Transfer, '1.000,00', '2026-12-11', 'Reserva', ['toAccountId' => $this->savings->id]);
    $record(TransactionType::Expense, '90,00', '2026-11-28', 'Mercado novembro');

    Transaction::factory()->create(['description' => 'Gasto de outra pessoa', 'occurred_on' => '2026-12-10']);
});

function totals($component): array
{
    $summary = $component->viewData('summary');

    return [$summary->income->format(), $summary->expenses->format(), $summary->result()->format(), $summary->pendingCount];
}

it('sends guests to the login page', function () {
    $this->get(route('transactions.index'))->assertRedirect(route('login'));
});

it('lists the current month of the signed in user, newest first', function () {
    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertOk()
        ->assertSeeInOrder(['Conta de luz', 'Reserva', 'Aluguel dezembro', 'Salário dezembro'])
        ->assertSee('Moradia › Aluguel')
        ->assertDontSee('Mercado novembro')
        ->assertDontSee('Gasto de outra pessoa');
});

it('totals income and expenses without counting transfers', function () {
    $component = Livewire::actingAs($this->user)->test(TransactionList::class);

    expect(totals($component))->toBe(['R$ 5.000,00', '-R$ 1.920,00', 'R$ 3.080,00', 1])
        ->and($component->viewData('total')->format())->toBe('R$ 3.210,00');
});

it('moves between months', function () {
    Livewire::actingAs($this->user)->withQueryParams(['mes' => '2026-11'])->test(TransactionList::class)
        ->assertSee('Mercado novembro')
        ->assertDontSee('Aluguel dezembro')
        ->call('nextMonth')
        ->assertSet('month', '2026-12')
        ->assertSee('Aluguel dezembro')
        ->call('previousMonth')
        ->call('previousMonth')
        ->assertSet('month', '2026-10');
});

it('falls back to the current month on a malformed month', function () {
    Livewire::actingAs($this->user)->withQueryParams(['mes' => '2026-13'])->test(TransactionList::class)
        ->assertSee('Aluguel dezembro');
});

it('filters by account, category (with subcategories), type and status', function (array $filters, array $expected) {
    $component = Livewire::actingAs($this->user)->test(TransactionList::class);

    foreach ($filters as $property => $value) {
        $component->set($property, $value === 'housing' ? (string) $this->housing->id : ($value === 'savings' ? (string) $this->savings->id : $value));
    }

    $descriptions = $component->viewData('days')->flatten()->pluck('description')->all();

    expect($descriptions)->toBe($expected);
})->with([
    'parent category brings subcategories' => [['categoryFilter' => 'housing'], ['Conta de luz', 'Aluguel dezembro']],
    'savings account sees the transfer in' => [['accountFilter' => 'savings'], ['Reserva']],
    'only income' => [['typeFilter' => 'income'], ['Salário dezembro']],
    'only pending' => [['statusFilter' => 'pendentes'], ['Conta de luz']],
    'expenses already paid' => [['typeFilter' => 'expense', 'statusFilter' => 'pagos'], ['Aluguel dezembro']],
]);

it('creates an expense from the modal', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->assertSet('form.occurredOn', '2026-12-15')
        ->set('form.type', 'expense')
        ->set('form.description', 'Farmácia')
        ->set('form.amount', '45,90')
        ->set('form.accountId', (string) $this->checking->id)
        ->set('form.categoryId', (string) $this->housing->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertSee('Farmácia');

    $created = Transaction::query()->where('description', 'Farmácia')->sole();

    expect($created->amount->cents)->toBe(-4590)
        ->and($created->user_id)->toBe($this->user->id);
});

it('creates a transfer from the modal and shows ledger errors next to the field', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.type', 'transfer')
        ->set('form.description', 'Guardar')
        ->set('form.amount', '10,00')
        ->set('form.accountId', (string) $this->checking->id)
        ->set('form.toAccountId', (string) $this->checking->id)
        ->call('save')
        ->assertHasErrors('form.toAccountId')
        ->set('form.toAccountId', (string) $this->savings->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Transaction::query()->where('description', 'Guardar')->count())->toBe(2);
});

it('rejects a category of the wrong kind with a message on the category field', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.type', 'income')
        ->set('form.description', 'Bônus')
        ->set('form.amount', '10,00')
        ->set('form.accountId', (string) $this->checking->id)
        ->set('form.categoryId', (string) $this->rent->id)
        ->call('save')
        ->assertHasErrors(['form.categoryId' => 'Escolha uma categoria de receita.']);
});

it('validates the form', function (string $field, string $value) {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set(['form.description' => 'Teste', 'form.amount' => '10,00', 'form.accountId' => (string) $this->checking->id])
        ->set("form.{$field}", $value)
        ->call('save')
        ->assertHasErrors("form.{$field}");
})->with([
    ['description', '  '],
    ['amount', 'dez reais'],
    ['amount', '-5,00'],
    ['occurredOn', '15/12/2026'],
    ['accountId', ''],
]);

it('edits a transfer with both accounts loaded in the form', function () {
    $transfer = Transaction::query()->where('description', 'Reserva')->where('account_id', $this->savings->id)->sole();

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('edit', $transfer->id)
        ->assertSet('form.type', 'transfer')
        ->assertSet('form.accountId', (string) $this->checking->id)
        ->assertSet('form.toAccountId', (string) $this->savings->id)
        ->assertSet('form.amount', '1.000,00')
        ->set('form.amount', '700,00')
        ->call('save')
        ->assertHasNoErrors();

    expect(Transaction::query()->where('description', 'Reserva')->pluck('amount')->map->cents->sort()->values()->all())->toBe([-70000, 70000]);
});

it('clears the category when switching between income and expense', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.categoryId', (string) $this->rent->id)
        ->set('form.type', 'income')
        ->assertSet('form.categoryId', '');
});

it('toggles paid and deletes', function () {
    $bill = Transaction::query()->where('description', 'Conta de luz')->sole();

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('togglePaid', $bill->id)
        ->call('delete', Transaction::query()->where('description', 'Aluguel dezembro')->value('id'));

    expect($bill->fresh()->paid)->toBeTrue()
        ->and(Transaction::query()->where('description', 'Aluguel dezembro')->exists())->toBeFalse();
});

it('answers 404 for transactions of another user, whatever the action', function (string $action) {
    $foreign = Transaction::query()->where('description', 'Gasto de outra pessoa')->sole();

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call($action, $foreign->id)
        ->assertNotFound();

    expect($foreign->fresh()?->paid)->toBeTrue();
})->with(['edit', 'togglePaid', 'delete']);

it('shows the derived balance on the accounts screen and keeps accounts with history', function () {
    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->assertSeeHtml('data-balance="'.$this->checking->id.'">R$ 2.210,00<')
        ->call('delete', $this->checking->id)
        ->assertSet('problem', 'A conta "Corrente" tem lançamentos. Arquive-a para tirá-la das listas sem perder o histórico.');

    expect($this->checking->fresh())->not->toBeNull();
});

it('dims the totals and the list while a filter or month change loads, and stacks the header on phones', function () {
    $html = $this->actingAs($this->user)->get(route('transactions.index'))->assertOk()->getContent();

    foreach (['totals', 'list'] as $area) {
        expect($html)->toMatch('/wire:loading\.class="opacity-60" wire:loading\.attr="aria-busy" wire:target="previousMonth,nextMonth,accountFilter,categoryFilter,typeFilter,statusFilter" data-loading="'.$area.'"/');
    }

    expect($html)->toContain('flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between')
        ->and($html)->toContain('data-scroll-hint')
        ->and($html)->toMatch('/<a href="[^"]+\/lancamentos"\s+aria-current="page"/');
});
