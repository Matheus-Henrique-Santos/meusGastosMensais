<?php

use App\Enums\Frequency;
use App\Enums\TransactionType;
use App\Finance\RecurringGenerator;
use App\Livewire\Recurring\RecurringManager;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->housing = Category::factory()->for($this->user)->create(['name' => 'Moradia']);
    $this->salary = Category::factory()->for($this->user)->income()->create(['name' => 'Salário']);
});

it('sends guests to the login page and lists the page in the menu', function () {
    $this->get(route('recurring.index'))->assertRedirect(route('login'));

    $this->actingAs($this->user)->get(route('recurring.index'))
        ->assertOk()
        ->assertSeeLivewire(RecurringManager::class);
});

it('creates a recurrence and writes its upcoming entries right away', function () {
    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->assertSee('Nenhuma recorrência ainda')
        ->call('create')
        ->assertSet('form.startsOn', '2026-12-05')
        ->set('form.description', '  Aluguel  ')
        ->set('form.amount', '1.500,00')
        ->set('form.accountId', (string) $this->account->id)
        ->set('form.categoryId', (string) $this->housing->id)
        ->set('form.startsOn', '2026-12-31')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Aluguel')
        ->assertSee('Todo dia 31 (ou o último dia do mês)')
        ->assertSee('31/12/2026');

    $recurring = RecurringTransaction::query()->sole();
    expect([$recurring->user_id, $recurring->type, $recurring->frequency, $recurring->amount->cents, $recurring->description])
        ->toBe([$this->user->id, TransactionType::Expense, Frequency::Monthly, 150000, 'Aluguel'])
        ->and(Transaction::query()->where('recurring_id', $recurring->id)->pluck('paid')->all())->toBe([false]);
});

it('validates the recurrence', function (string $field, mixed $value) {
    $other = Category::factory()->create();
    $value = match ($value) {
        'income-category' => (string) $this->salary->id,
        'foreign-category' => (string) $other->id,
        'archived-account' => (string) Account::factory()->for($this->user)->archived()->create()->id,
        default => $value,
    };

    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('create')
        ->set('form.description', 'Aluguel')
        ->set('form.amount', '100,00')
        ->set('form.accountId', (string) $this->account->id)
        ->set("form.{$field}", $value)
        ->call('save')
        ->assertHasErrors("form.{$field}");

    expect(RecurringTransaction::query()->count())->toBe(0);
})->with([
    'no description' => ['description', ''],
    'zero amount' => ['amount', '0,00'],
    'income category on an expense' => ['categoryId', 'income-category'],
    'someone else\'s category' => ['categoryId', 'foreign-category'],
    'archived account' => ['accountId', 'archived-account'],
    'unknown frequency' => ['frequency', 'daily'],
    'ends before it starts' => ['endsOn', '2026-12-01'],
]);

it('clears the category when switching between expense and income', function () {
    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('create')
        ->set('form.categoryId', (string) $this->housing->id)
        ->set('form.type', 'income')
        ->assertSet('form.categoryId', '')
        ->assertSee('Salário')
        ->assertDontSee('Moradia');
});

it('does not bring back an occurrence already paid on another day or deleted when the amount changes', function () {
    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('create')
        ->set('form.description', 'Faxina')
        ->set('form.amount', '200,00')
        ->set('form.accountId', (string) $this->account->id)
        ->set('form.frequency', Frequency::Weekly->value)
        ->set('form.startsOn', '2026-12-10')
        ->call('save')
        ->assertHasNoErrors();

    $at = fn (string $date): Transaction => Transaction::query()->whereDate('occurred_on', $date)->sole();

    Livewire::test(TransactionList::class)
        ->call('edit', $at('2026-12-10')->id)
        ->set('form.occurredOn', '2026-12-05')
        ->set('form.paid', true)
        ->call('save')
        ->assertHasNoErrors()
        ->call('delete', $at('2026-12-17')->id);

    $edit = fn (string $field, string $value) => Livewire::test(RecurringManager::class)
        ->call('edit', RecurringTransaction::query()->sole()->id)
        ->set($field, $value)
        ->call('save')
        ->assertHasNoErrors();

    $edit('form.amount', '250,00');

    $entries = fn (): array => Transaction::query()->orderBy('occurred_on')->get()
        ->mapWithKeys(fn (Transaction $t): array => [$t->occurred_on->toDateString() => $t->amount->cents])->all();

    expect($entries())->toBe(['2026-12-05' => -20000, '2026-12-24' => -25000, '2026-12-31' => -25000]);

    // Ending sooner and changing one's mind.
    $edit('form.endsOn', '2026-12-25');
    expect(array_keys($entries()))->toBe(['2026-12-05', '2026-12-24']);

    $edit('form.endsOn', '');
    expect(array_keys($entries()))->toBe(['2026-12-05', '2026-12-24', '2026-12-31']);

    // Another day of the week is another schedule.
    $edit('form.startsOn', '2026-12-11');
    expect(array_keys($entries()))->toBe(['2026-12-05', '2026-12-11', '2026-12-18', '2026-12-25', '2027-01-01']);
});

it('edits only what is ahead and deletes keeping the past', function () {
    $recurring = RecurringTransaction::factory()->for($this->account)->create([
        'user_id' => $this->user->id,
        'description' => 'Academia',
        'frequency' => Frequency::Weekly,
        'starts_on' => '2026-11-28',
        'amount' => Money::parse('50,00'),
    ]);
    app(RecurringGenerator::class)->run(CarbonImmutable::today());

    $component = Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('edit', $recurring->id)
        ->assertSet('form.amount', '50,00')
        ->set('form.amount', '60,00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Recorrência atualizada; os lançamentos pendentes a partir de hoje foram refeitos.');

    $amounts = fn (): array => Transaction::query()->where('recurring_id', $recurring->id)->orderBy('occurred_on')->get()
        ->mapWithKeys(fn (Transaction $t): array => [$t->occurred_on->toDateString() => $t->amount->cents])->all();

    expect($amounts())->toBe([
        '2026-11-28' => -5000,
        '2026-12-05' => -6000,
        '2026-12-12' => -6000,
        '2026-12-19' => -6000,
        '2026-12-26' => -6000,
        '2027-01-02' => -6000,
    ]);

    $component->call('delete', $recurring->id)->assertSee('Nenhuma recorrência ainda');

    expect(Transaction::query()->pluck('occurred_on')->map->toDateString()->all())->toBe(['2026-11-28'])
        ->and(Transaction::query()->sole()->recurring_id)->toBeNull();
});

it('hides other people\'s recurrences', function () {
    $theirs = RecurringTransaction::factory()->create();

    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->assertDontSee($theirs->description)
        ->call('edit', $theirs->id)
        ->assertNotFound();

    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('delete', $theirs->id)
        ->assertNotFound();

    expect($theirs->fresh())->not->toBeNull();
});
