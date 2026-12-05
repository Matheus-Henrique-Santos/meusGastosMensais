<?php

use App\Enums\TransactionType;
use App\Events\ExpensesRecorded;
use App\Finance\BudgetLine;
use App\Finance\BudgetMonitor;
use App\Finance\BudgetReport;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->food = Category::factory()->for($this->user)->create(['name' => 'Alimentação']);
    $this->market = Category::factory()->childOf($this->food)->create(['name' => 'Mercado']);
    $this->ledger = app(Ledger::class);
    $this->month = CarbonImmutable::parse('2026-12-01');
});

function spend(string $amount, int $accountId, int $categoryId, array $overrides = []): Entry
{
    return new Entry(...array_merge([
        'type' => TransactionType::Expense,
        'amount' => Money::parse($amount),
        'occurredOn' => CarbonImmutable::parse('2026-12-10'),
        'description' => 'Compra',
        'accountId' => $accountId,
        'categoryId' => $categoryId,
    ], $overrides));
}

function budgetFor(Category $category, string $amount, string $month = '2026-12-01'): Budget
{
    return Budget::factory()->for($category)->create([
        'user_id' => $category->user_id,
        'month' => $month,
        'amount' => Money::parse($amount),
    ]);
}

it('counts paid expenses of the month, rolling subcategories up into the parent', function () {
    Event::fake([ExpensesRecorded::class]);

    $parent = budgetFor($this->food, '1.000,00');
    $child = budgetFor($this->market, '500,00');

    $this->ledger->save($this->user, spend('100,00', $this->checking->id, $this->food->id));
    $this->ledger->save($this->user, spend('250,00', $this->checking->id, $this->market->id));
    // Not counted: pending, another month, and a transfer.
    $this->ledger->save($this->user, spend('999,00', $this->checking->id, $this->market->id, ['paid' => false]));
    $this->ledger->save($this->user, spend('999,00', $this->checking->id, $this->food->id, ['occurredOn' => CarbonImmutable::parse('2026-11-30')]));
    $savings = Account::factory()->for($this->user)->create();
    $this->ledger->save($this->user, new Entry(TransactionType::Transfer, Money::parse('300,00'), CarbonImmutable::parse('2026-12-10'), 'Reserva', $this->checking->id, toAccountId: $savings->id));

    $lines = BudgetReport::for($this->user, $this->month)->keyBy(fn (BudgetLine $line): int => $line->budget->id);

    expect($lines[$parent->id]->spent->cents)->toBe(35000)
        ->and($lines[$parent->id]->percent())->toBe(35)
        ->and($lines[$parent->id]->remaining()->cents)->toBe(65000)
        ->and($lines[$child->id]->spent->cents)->toBe(25000)
        ->and($lines[$child->id]->status())->toBe('ok');
});

it('builds the report in a fixed number of queries', function () {
    $queriesFor = function (int $budgets): int {
        foreach (range(1, $budgets) as $i) {
            $category = Category::factory()->for($this->user)->create();
            Category::factory()->childOf($category)->create();
            budgetFor($category, '100,00');
            Transaction::factory()->for($this->checking)->create(['category_id' => $category->id, 'occurred_on' => '2026-12-03']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        BudgetReport::for($this->user, $this->month)->each(fn (BudgetLine $line) => $line->budget->category->fullName());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queriesFor(1))->toBe($queriesFor(5));
});

it('alerts once at 80% and once at 100%', function () {
    Notification::fake();
    budgetFor($this->food, '100,00');

    $this->ledger->save($this->user, spend('79,99', $this->checking->id, $this->food->id));
    Notification::assertNothingSent();

    $this->ledger->save($this->user, spend('0,01', $this->checking->id, $this->market->id));
    $this->ledger->save($this->user, spend('5,00', $this->checking->id, $this->food->id));

    Notification::assertSentToTimes($this->user, BudgetThresholdReached::class, 1);
    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $n): bool => $n->threshold === 80 && $n->spentCents === 8000 && $n->category === 'Alimentação');

    $this->ledger->save($this->user, spend('15,00', $this->checking->id, $this->food->id));
    $this->ledger->save($this->user, spend('50,00', $this->checking->id, $this->food->id));

    Notification::assertSentToTimes($this->user, BudgetThresholdReached::class, 2);
    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $n): bool => $n->threshold === 100 && $n->spentCents === 10000);
});

it('sends only the higher alert when both thresholds are crossed at once', function () {
    Notification::fake();
    budgetFor($this->food, '100,00');

    $this->ledger->save($this->user, spend('120,00', $this->checking->id, $this->food->id));

    Notification::assertSentToTimes($this->user, BudgetThresholdReached::class, 1);
    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $n): bool => $n->threshold === 100);
    expect(DB::table('budget_alerts')->pluck('threshold')->sort()->values()->all())->toBe([80, 100]);
});

it('ignores pending expenses until they are paid', function () {
    Notification::fake();
    budgetFor($this->food, '100,00');

    $bill = $this->ledger->save($this->user, spend('90,00', $this->checking->id, $this->food->id, ['paid' => false]));
    Notification::assertNothingSent();

    $this->ledger->setPaid($bill, true);
    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $n): bool => $n->threshold === 80);
});

it('checks the months of every instalment of a card purchase', function () {
    Notification::fake();
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create();
    budgetFor($this->food, '100,00', '2027-01-01');

    $this->ledger->purchase($this->user, spend('300,00', $card->id, $this->food->id, ['occurredOn' => CarbonImmutable::parse('2026-12-10')]), 3);

    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $n): bool => $n->month === '2027-01' && $n->threshold === 100);
});

it('alerts again after the budget is raised and overspent again', function () {
    Notification::fake();
    $budget = budgetFor($this->food, '100,00');
    $this->ledger->save($this->user, spend('100,00', $this->checking->id, $this->food->id));

    $budget->update(['amount' => Money::parse('200,00')]);
    app(BudgetMonitor::class)->rearm($this->user, $budget);
    expect(DB::table('budget_alerts')->where('budget_id', $budget->id)->count())->toBe(0);

    $this->ledger->save($this->user, spend('70,00', $this->checking->id, $this->food->id));

    Notification::assertSentToTimes($this->user, BudgetThresholdReached::class, 2);
});

it('keeps other people out of the totals', function () {
    budgetFor($this->food, '100,00');
    $stranger = User::factory()->create();
    $theirs = Category::factory()->for($stranger)->create();
    Transaction::factory()->for(Account::factory()->for($stranger))->create(['category_id' => $theirs->id, 'occurred_on' => '2026-12-05']);

    expect(BudgetReport::for($this->user, $this->month)->sole()->spent->cents)->toBe(0)
        ->and(BudgetReport::for($stranger, $this->month))->toBeEmpty();
});

it('allows one budget per category and month, always positive and on the first day', function (array $attributes) {
    $budget = budgetFor($this->food, '100,00');

    DB::table('budgets')->insert(array_merge([
        'user_id' => $this->user->id,
        'category_id' => $this->market->id,
        'month' => '2026-12-01',
        'amount' => 100,
    ], $attributes, $attributes === [] ? ['category_id' => $budget->category_id] : []));
})->with([
    'duplicate' => [[]],
    'zero' => [['amount' => 0]],
    'mid-month' => [['month' => '2026-12-15']],
])->throws(QueryException::class);
