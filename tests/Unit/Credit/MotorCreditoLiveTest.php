<?php

use App\Credit\InvalidLoan;
use App\Credit\LoanInstallment;
use App\Credit\LoanMethod;
use App\Credit\LoanRequest;
use App\Credit\LocalLoanSimulator;
use App\Credit\MotorCreditoLoanSimulator;
use App\Support\Money;
use Carbon\CarbonImmutable;

// Runs against a real motor-credito (MOTOR_CREDITO_LIVE_URL, MOTOR_CREDITO_LIVE_KEY; not
// the app's MOTOR_CREDITO_* from .env, so a normal test run never calls a service). The
// service's CI starts it with ./dev.sh up and runs this group from a checkout of this repo.

beforeEach(function () {
    $url = getenv('MOTOR_CREDITO_LIVE_URL');

    if (! is_string($url) || $url === '') {
        $this->markTestSkipped('MOTOR_CREDITO_LIVE_URL não definido: teste contra o motor-credito real.');
    }

    $key = getenv('MOTOR_CREDITO_LIVE_KEY');

    config([
        'credit.motor_credito.url' => rtrim($url, '/'),
        'credit.motor_credito.key' => is_string($key) && $key !== '' ? $key : 'mc_dev_matheus_123',
        'credit.motor_credito.fallback' => false,
    ]);
});

function liveSchedule(array $installments): array
{
    return array_map(fn (LoanInstallment $i) => [
        $i->number, $i->dueDate->toDateString(), $i->payment->cents, $i->interest->cents, $i->amortization->cents, $i->balance->cents,
    ], $installments);
}

it('gives the same installments as the local calculation, cent by cent', function (int $cents, int $term, string $rate, LoanMethod $method, int $daysToFirstDue) {
    // IOF paid up front: the schedule is then the plain Price/SAC on the principal.
    $request = new LoanRequest(Money::fromCents($cents), $term, $rate, $method, CarbonImmutable::today()->addDays($daysToFirstDue), financeIof: false);

    $remote = app(MotorCreditoLoanSimulator::class)->simulate($request);
    $local = app(LocalLoanSimulator::class)->simulate($request);

    expect($remote->fromService)->toBeTrue()
        ->and(liveSchedule($remote->installments))->toBe(liveSchedule($local->installments));
})->with([
    'Price 10 mil 12x 1%' => [1_000_000, 12, '0.01', LoanMethod::Price, 30],
    'Price 100 mil 360x 1%' => [10_000_000, 360, '0.01', LoanMethod::Price, 30],
    'Price 72x 20%' => [1_000_000, 72, '0.2', LoanMethod::Price, 30],
    'Price 420x 0,85%' => [123_456_789, 420, '0.0085', LoanMethod::Price, 20],
    'SAC 12.345,67 48x 3,49%' => [1_234_567, 48, '0.0349', LoanMethod::Sac, 30],
    'SAC centavos no limite' => [13, 12, '0.05', LoanMethod::Sac, 30],
    'sem juros' => [100_001, 7, '0', LoanMethod::Price, 30],
    'Price com carência de 75 dias' => [1_000_000, 24, '0.0199', LoanMethod::Price, 75],
    'SAC com carência de 200 dias' => [5_000_000, 36, '0.015', LoanMethod::Sac, 200],
])->group('credito-live');

it('adds IOF and CET when the IOF is financed', function () {
    $request = new LoanRequest(Money::fromCents(1_000_000), 12, '0.01', LoanMethod::Price, CarbonImmutable::today()->addDays(30));

    $simulation = app(MotorCreditoLoanSimulator::class)->simulate($request);

    expect($simulation->iof?->cents)->toBeGreaterThan(0)
        ->and($simulation->financed->cents)->toBe($simulation->released->cents + $simulation->iof->cents)
        ->and((float) $simulation->cetMonthly)->toBeGreaterThan(0.01)
        ->and((float) $simulation->cetYearly)->toBeGreaterThan((float) $simulation->cetMonthly)
        ->and(array_sum(array_map(fn (LoanInstallment $i) => $i->amortization->cents, $simulation->installments)))->toBe($simulation->financed->cents);
})->group('credito-live');

it('turns the service refusals into form errors', function () {
    // A date the form would stop, sent straight to the service: it answers in_the_past.
    $request = new LoanRequest(Money::fromCents(1_000_000), 12, '0.01', LoanMethod::Price, CarbonImmutable::today()->subDay());

    expect(fn () => app(MotorCreditoLoanSimulator::class)->simulate($request))
        ->toThrow(fn (InvalidLoan $invalid) => expect($invalid->errors)->toBe(['firstDueDate' => 'O 1º vencimento não pode ser antes de hoje.']));
})->group('credito-live');
