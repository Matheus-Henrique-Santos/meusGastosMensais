<?php

use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Livewire\Budgets\BudgetManager;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create();
    $this->food = Category::factory()->for($this->user)->create(['name' => 'Alimentação']);
    $this->leisure = Category::factory()->for($this->user)->create(['name' => 'Lazer']);
});

it('sends guests to the login page and shows the page in the menu', function () {
    $this->get(route('budgets.index'))->assertRedirect(route('login'));

    $this->actingAs($this->user)->get(route('budgets.index'))
        ->assertOk()
        ->assertSee('Orçamentos')
        ->assertSeeLivewire(BudgetManager::class);
});

it('creates, edits and deletes a budget of the month', function () {
    $component = Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->assertSet('month', '2026-12')
        ->assertSee('Nenhum orçamento neste mês')
        ->call('create')
        ->set('form.categoryId', (string) $this->food->id)
        ->set('form.amount', '1.200,00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Orçamento criado.')
        ->assertSee('R$ 1.200,00');

    $budget = Budget::query()->sole();
    expect([$budget->user_id, $budget->category_id, $budget->month->toDateString(), $budget->amount->cents])
        ->toBe([$this->user->id, $this->food->id, '2026-12-01', 120000]);

    $component->call('edit', $budget->id)
        ->assertSet('form.amount', '1.200,00')
        ->assertSee('Alimentação')
        ->set('form.amount', '900,00')
        ->call('save')
        ->assertSet('notice', 'Orçamento atualizado.');

    expect($budget->fresh()->amount->cents)->toBe(90000);

    $component->call('delete', $budget->id);
    expect(Budget::query()->count())->toBe(0);
});

it('validates the budget', function (mixed $category, string $amount, string $field) {
    $categoryId = $category instanceof Closure ? $category->call($this) : $category;

    Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->call('create')
        ->set('form.categoryId', (string) $categoryId)
        ->set('form.amount', $amount)
        ->call('save')
        ->assertHasErrors($field);
})->with([
    'zero' => [fn () => $this->food->id, '0,00', 'form.amount'],
    'not money' => [fn () => $this->food->id, 'abc', 'form.amount'],
    'income category' => [fn () => Category::factory()->for($this->user)->income()->create()->id, '10,00', 'form.categoryId'],
    'someone else' => [fn () => Category::factory()->create()->id, '10,00', 'form.categoryId'],
    'already budgeted' => [function () {
        Budget::factory()->for($this->food)->create(['user_id' => $this->user->id, 'month' => '2026-12-01']);

        return $this->food->id;
    }, '10,00', 'form.categoryId'],
]);

it('shows progress and totals for the month', function () {
    Budget::factory()->for($this->food)->create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => Money::parse('100,00')]);
    Budget::factory()->for($this->leisure)->create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => Money::parse('200,00')]);
    $ledger = app(Ledger::class);
    $ledger->save($this->user, new Entry(TransactionType::Expense, Money::parse('130,00'), CarbonImmutable::parse('2026-12-02'), 'Mercado', $this->account->id, $this->food->id));
    $ledger->save($this->user, new Entry(TransactionType::Expense, Money::parse('170,00'), CarbonImmutable::parse('2026-12-03'), 'Show', $this->account->id, $this->leisure->id));

    Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->assertSeeHtml('data-budget="Alimentação" data-status="over"')
        ->assertSeeHtml('data-budget="Lazer" data-status="warning"')
        ->assertSee('R$ 30,00 acima do planejado')
        ->assertSee('restam R$ 30,00')
        ->assertSeeHtml('data-total="planned">R$ 300,00')
        ->assertSeeHtml('data-total="spent">R$ 300,00')
        ->assertSee('Orçamento de Alimentação estourado em dezembro de 2026')
        ->assertSee('Lazer chegou a 80% do orçamento de dezembro de 2026')
        ->call('dismissAlerts')
        ->assertDontSee('Orçamento de Alimentação estourado');

    expect($this->user->unreadNotifications()->count())->toBe(0);
});

it('adds up a subcategory once when its parent has a budget too', function () {
    $market = Category::factory()->for($this->user)->create(['name' => 'Mercado', 'parent_id' => $this->food->id]);

    $component = Livewire::actingAs($this->user)->test(BudgetManager::class);

    foreach ([[$this->food, '2.000,00'], [$market, '1.500,00'], [$this->leisure, '300,00']] as [$category, $amount]) {
        $component->call('create')
            ->set('form.categoryId', (string) $category->id)
            ->set('form.amount', $amount)
            ->call('save')
            ->assertHasNoErrors();
    }

    app(Ledger::class)->save($this->user, new Entry(
        TransactionType::Expense, Money::parse('1.500,00'), CarbonImmutable::today(), 'Compra do mês', $this->account->id, $market->id,
    ));

    $component->call('$refresh')
        ->assertSeeHtml('data-total="planned">R$ 2.300,00')
        ->assertSeeHtml('data-total="spent">R$ 1.500,00')
        ->assertSeeHtml('data-total="available">R$ 800,00');

    // Without the parent's budget the subcategory stands on its own.
    $component->call('delete', Budget::query()->where('category_id', $this->food->id)->sole()->id)
        ->assertSeeHtml('data-total="planned">R$ 1.800,00')
        ->assertSeeHtml('data-total="spent">R$ 1.500,00');
});

it('copies the previous month without touching budgets already set', function () {
    Budget::factory()->for($this->food)->create(['user_id' => $this->user->id, 'month' => '2026-11-01', 'amount' => Money::parse('500,00')]);
    Budget::factory()->for($this->leisure)->create(['user_id' => $this->user->id, 'month' => '2026-11-01', 'amount' => Money::parse('300,00')]);
    Budget::factory()->for($this->leisure)->create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => Money::parse('150,00')]);

    Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->call('copyPrevious')
        ->assertSet('notice', '1 orçamento copiado do mês anterior.')
        ->call('copyPrevious')
        ->assertSet('notice', 'Nada a copiar: o mês anterior não tem orçamentos que faltem aqui.');

    expect(Budget::query()->whereDate('month', '2026-12-01')->orderBy('category_id')->pluck('amount', 'category_id')->map->cents->all())
        ->toBe([$this->food->id => 50000, $this->leisure->id => 15000]);
});

it('alerts when a lowered budget is already past a threshold', function () {
    Notification::fake();
    $budget = Budget::factory()->for($this->food)->create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => Money::parse('1.000,00')]);
    app(Ledger::class)->save($this->user, new Entry(TransactionType::Expense, Money::parse('90,00'), CarbonImmutable::parse('2026-12-02'), 'Mercado', $this->account->id, $this->food->id));
    Notification::assertNothingSent();

    Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->call('edit', $budget->id)
        ->set('form.amount', '100,00')
        ->call('save');

    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $n): bool => $n->threshold === 80);
});

it('navigates months through the query string', function () {
    Budget::factory()->for($this->food)->create(['user_id' => $this->user->id, 'month' => '2027-01-01']);

    Livewire::actingAs($this->user)->withQueryParams(['mes' => '2027-01'])->test(BudgetManager::class)
        ->assertSee('janeiro de 2027')
        ->assertSee('Alimentação')
        ->call('previousMonth')
        ->assertSet('month', '2026-12')
        ->assertSee('Nenhum orçamento neste mês');
});

it('hides other people\'s budgets', function () {
    $theirs = Budget::factory()->create(['month' => '2026-12-01']);

    Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->call('edit', $theirs->id)
        ->assertNotFound();

    Livewire::actingAs($this->user)->test(BudgetManager::class)
        ->call('delete', $theirs->id)
        ->assertNotFound();

    expect($theirs->fresh())->not->toBeNull();
});

it('mails the alert with a link to the month', function () {
    $mail = (new BudgetThresholdReached('Alimentação', '2026-12', 80, 8000, 10000))->toMail($this->user);

    expect($mail->subject)->toBe('Alimentação chegou a 80% do orçamento de dezembro de 2026')
        ->and($mail->introLines[0])->toBe('Você já gastou R$ 80,00 de R$ 100,00 planejados para Alimentação.')
        ->and($mail->actionUrl)->toBe(route('budgets.index', ['mes' => '2026-12']));
});
