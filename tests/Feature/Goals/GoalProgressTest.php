<?php

use App\Enums\TransactionType;
use App\Finance\GoalProgress;
use App\Finance\GoalStatus;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    $this->user = User::factory()->create();
});

function goalStatus(string $target, string $saved, ?string $due): GoalStatus
{
    $goal = SavingsGoal::factory()->make(['target' => Money::parse($target), 'due_on' => $due]);

    return new GoalStatus($goal, Money::parse($saved), CarbonImmutable::parse('2026-12-15'));
}

it('spreads what is missing over the months left, this one included, rounding up', function () {
    // December, January and February: R$ 1.000,00 / 3 = 333,333… → 333,34.
    $status = goalStatus('1.000,00', '0,00', '2027-02-10');

    expect($status->monthsLeft())->toBe(3)
        ->and($status->monthly()?->format())->toBe('R$ 333,34')
        ->and($status->missing()->format())->toBe('R$ 1.000,00');

    expect(goalStatus('1.000,00', '400,00', '2026-12-31')->monthly()?->format())->toBe('R$ 600,00')
        ->and(goalStatus('1.000,00', '0,00', null)->monthly())->toBeNull();
});

it('is achieved once the saved amount reaches the target, even past it', function () {
    $status = goalStatus('500,00', '650,00', '2027-06-01');

    expect($status->achieved())->toBeTrue()
        ->and($status->share())->toBe(1.0)
        ->and($status->missing()->isZero())->toBeTrue()
        ->and($status->monthly())->toBeNull();
});

it('flags a goal whose deadline passed without reaching it', function () {
    $status = goalStatus('500,00', '100,00', '2026-12-14');

    expect($status->overdue())->toBeTrue()
        ->and($status->monthly())->toBeNull()
        ->and(goalStatus('500,00', '500,00', '2026-12-14')->overdue())->toBeFalse();
});

it('follows the balance of the linked account, so a transfer into it counts', function () {
    $checking = Account::factory()->for($this->user)->create(['opening_balance' => Money::parse('2.000,00')]);
    $savings = Account::factory()->for($this->user)->create(['name' => 'Poupança', 'opening_balance' => Money::parse('100,00')]);
    SavingsGoal::factory()->for($this->user)->create(['account_id' => $savings->id, 'target' => Money::parse('1.000,00')]);

    $id = (string) Str::uuid();

    foreach ([[$checking, '-300,00'], [$savings, '300,00']] as [$account, $amount]) {
        Transaction::factory()->for($account)->create([
            'user_id' => $this->user->id,
            'type' => TransactionType::Transfer,
            'amount' => Money::parse($amount),
            'transfer_id' => $id,
        ]);
    }

    $status = app(GoalProgress::class)->for($this->user)->sole();

    expect($status->saved->format())->toBe('R$ 400,00')
        ->and($status->share())->toBe(0.4);
});

it('adds up contributions and withdrawals recorded by hand', function () {
    $goal = SavingsGoal::factory()->for($this->user)->create(['target' => Money::parse('1.000,00')]);
    $goal->contributions()->create(['amount' => Money::parse('300,00'), 'contributed_on' => '2026-12-01']);
    $goal->contributions()->create(['amount' => Money::parse('-50,00'), 'contributed_on' => '2026-12-10']);

    SavingsGoal::factory()->for($this->user)->create()->contributions()->create(['amount' => Money::parse('999,00'), 'contributed_on' => '2026-12-01']);

    $statuses = app(GoalProgress::class)->for($this->user)->keyBy(fn (GoalStatus $status) => $status->goal->id);

    expect($statuses[$goal->id]->saved->format())->toBe('R$ 250,00');
});

it('lists goals with a deadline first, the closest first', function () {
    foreach ([['Sem prazo', null], ['Longe', '2027-12-01'], ['Perto', '2027-01-01']] as [$name, $due]) {
        SavingsGoal::factory()->for($this->user)->create(['name' => $name, 'due_on' => $due]);
    }

    expect(app(GoalProgress::class)->for($this->user)->map(fn (GoalStatus $status) => $status->goal->name)->all())
        ->toBe(['Perto', 'Longe', 'Sem prazo']);
});
