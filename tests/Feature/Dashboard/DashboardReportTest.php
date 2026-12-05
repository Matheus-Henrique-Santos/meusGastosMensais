<?php

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Dashboard\DashboardReport;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));

    $this->user = User::factory()->create(['name' => 'Ana Souza']);
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente', 'opening_balance' => Money::parse('1.000,00')]);
    $this->savings = Account::factory()->for($this->user)->create(['name' => 'Reserva']);
    $this->card = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão']);

    $this->home = Category::factory()->for($this->user)->create(['name' => 'Moradia']);
    $this->rent = Category::factory()->childOf($this->home)->create(['name' => 'Aluguel']);
    $this->fun = Category::factory()->for($this->user)->create(['name' => 'Lazer']);
    $this->salary = Category::factory()->for($this->user)->income()->create(['name' => 'Salário']);
});

function dashEntry(Account $account, string $amount, string $date, ?Category $category = null, bool $paid = true, string $description = 'Lançamento'): Transaction
{
    $money = Money::parse($amount);

    return Transaction::factory()->for($account)->create([
        'user_id' => $account->user_id,
        'category_id' => $category?->id,
        'type' => $money->isNegative() ? TransactionType::Expense : TransactionType::Income,
        'amount' => $money,
        'occurred_on' => $date,
        'paid' => $paid,
        'description' => $description,
    ]);
}

function dashTransfer(Account $from, Account $to, string $amount, string $date): void
{
    $id = (string) Str::uuid();

    foreach ([[$from, Money::parse($amount)->negate()], [$to, Money::parse($amount)]] as [$account, $money]) {
        Transaction::factory()->for($account)->create([
            'user_id' => $account->user_id,
            'type' => TransactionType::Transfer,
            'amount' => $money,
            'occurred_on' => $date,
            'transfer_id' => $id,
        ]);
    }
}

function seedMonth(object $test): void
{
    dashEntry($test->checking, '5.000,00', '2026-12-05', $test->salary, description: 'Salário');
    dashEntry($test->checking, '-1.200,00', '2026-12-10', $test->rent, description: 'Aluguel');
    dashEntry($test->checking, '-100,00', '2026-12-12', $test->home, description: 'Condomínio');
    dashEntry($test->card, '-300,00', '2026-12-11', $test->fun, description: 'Show');
    dashEntry($test->checking, '-80,00', '2026-12-13', description: 'Sem categoria');
    dashEntry($test->checking, '-250,00', '2026-12-18', $test->home, paid: false, description: 'Conta de luz');
    dashEntry($test->checking, '-90,00', '2026-12-12', $test->home, paid: false, description: 'Internet atrasada');
    dashEntry($test->checking, '-999,00', '2026-12-30', $test->home, paid: false, description: 'Fora da janela');
    dashEntry($test->checking, '-700,00', '2026-11-20', $test->home, description: 'Mês passado');
    dashTransfer($test->checking, $test->savings, '500,00', '2026-12-14');
}

it('adds up the month without transfers, pending entries or card debt in the balance', function () {
    seedMonth($this);

    $overview = app(DashboardReport::class)->for($this->user);

    // Corrente: 1.000 + 5.000 − 1.200 − 100 − 80 − 700 − 500 = 3.420; Reserva: 500. Cartão fica fora.
    expect($overview->balance->format())->toBe('R$ 3.920,00')
        ->and($overview->accountsCount)->toBe(2)
        ->and($overview->income->format())->toBe('R$ 5.000,00')
        ->and($overview->expenses->format())->toBe('R$ 1.680,00')
        ->and($overview->result()->format())->toBe('R$ 3.320,00');
});

it('groups spending by top-level category, largest first', function () {
    seedMonth($this);

    $spending = app(DashboardReport::class)->for($this->user)->spending;

    expect(array_map(fn ($line) => [$line->name, $line->spent->format()], $spending))->toBe([
        ['Moradia', 'R$ 1.300,00'],
        ['Lazer', 'R$ 300,00'],
        ['Sem categoria', 'R$ 80,00'],
    ])
        ->and(round(array_sum(array_map(fn ($line) => $line->share, $spending)), 6))->toBe(1.0);
});

it('folds everything past the top six into "Outras"', function () {
    foreach (range(1, 8) as $n) {
        dashEntry($this->checking, '-'.$n.'0,00', '2026-12-02', Category::factory()->for($this->user)->create(['name' => "Categoria {$n}"]));
    }

    $spending = app(DashboardReport::class)->for($this->user)->spending;

    expect($spending)->toHaveCount(7)
        ->and($spending[0]->name)->toBe('Categoria 8')
        ->and([$spending[6]->name, $spending[6]->spent->format()])->toBe(['Outras', 'R$ 30,00']);
});

it('shows six months of cash flow ending in the current one', function () {
    seedMonth($this);
    dashEntry($this->checking, '-40,00', '2026-06-30', $this->fun);
    dashEntry($this->checking, '200,00', '2026-07-01', $this->salary);

    $flows = app(DashboardReport::class)->for($this->user)->cashFlow;

    expect(array_map(fn ($flow) => [$flow->month->format('Y-m'), $flow->income, $flow->expenses], $flows))->toBe([
        ['2026-07', 20000, 0],
        ['2026-08', 0, 0],
        ['2026-09', 0, 0],
        ['2026-10', 0, 0],
        ['2026-11', 0, 70000],
        ['2026-12', 500000, 168000],
    ]);
});

it('lists pending entries due within a week, overdue first', function () {
    seedMonth($this);

    $upcoming = app(DashboardReport::class)->for($this->user)->upcoming;

    expect($upcoming->pluck('description')->all())->toBe(['Internet atrasada', 'Conta de luz']);
});

it('traces the balance of the last thirty days back from today', function () {
    seedMonth($this);
    dashEntry($this->checking, '-50,00', '2026-12-20', description: 'Pago adiantado');

    $trend = app(DashboardReport::class)->for($this->user)->trend;

    $at = fn (string $day) => collect($trend)->first(fn ($point) => $point->day->toDateString() === $day)->balance->format();

    expect($trend)->toHaveCount(30)
        ->and($trend[0]->day->toDateString())->toBe('2026-11-16')
        ->and($trend[29]->day->toDateString())->toBe('2026-12-15')
        // The entry dated in the future is in the current balance but not in any day so far.
        ->and($at('2026-12-15'))->toBe('R$ 3.920,00')
        ->and($at('2026-12-13'))->toBe('R$ 3.920,00')
        ->and($at('2026-12-12'))->toBe('R$ 4.000,00')
        ->and($at('2026-12-04'))->toBe('R$ 300,00')
        ->and($at('2026-11-19'))->toBe('R$ 1.000,00')
        ->and($at('2026-11-20'))->toBe('R$ 300,00');
});

it('uses the same number of queries whatever the number of entries', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(DashboardReport::class)->for($this->user);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    seedMonth($this);
    $few = $count();

    foreach (range(1, 50) as $n) {
        dashEntry($this->checking, '-1,00', '2026-12-0'.(1 + $n % 9), Category::factory()->for($this->user)->create(), paid: $n % 3 !== 0);
    }

    expect($count())->toBe($few)->and($few)->toBeLessThanOrEqual(9);
});

it('never shows numbers of someone else', function () {
    seedMonth($this);

    $overview = app(DashboardReport::class)->for(User::factory()->create());

    expect($overview->isEmpty())->toBeTrue()
        ->and($overview->spending)->toBe([])
        ->and($overview->upcoming)->toBeEmpty()
        ->and($overview->income->isZero())->toBeTrue();
});
