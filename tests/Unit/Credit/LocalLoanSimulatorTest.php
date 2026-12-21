<?php

use App\Credit\LoanInstallment;
use App\Credit\LoanMethod;
use App\Credit\LoanRequest;
use App\Credit\LocalLoanSimulator;
use App\Support\Money;
use Carbon\CarbonImmutable;

// Reference values are motor-credito's (README and its unit tests): the local driver
// must give the same installments; the `credito-live` group checks it against the service.

function localLoan(int $cents, int $term, string $rate, LoanMethod $method = LoanMethod::Price, string $firstDue = '2027-01-31', string $today = '2027-01-01'): array
{
    $request = new LoanRequest(Money::fromCents($cents), $term, $rate, $method, CarbonImmutable::parse($firstDue));

    return (new LocalLoanSimulator)->simulate($request, CarbonImmutable::parse($today))->installments;
}

function loanCents(array $installments, string $field): array
{
    return array_map(fn (LoanInstallment $i) => $i->{$field}->cents, $installments);
}

it('builds Price re-amortized every month, without a balloon in the last installment', function () {
    $installments = localLoan(1_000_000, 12, '0.01');

    expect(loanCents($installments, 'payment'))->toBe([88849, 88849, 88849, 88849, 88849, 88849, 88849, 88848, 88849, 88848, 88849, 88849])
        ->and($installments[0]->interest->cents)->toBe(10000)
        ->and($installments[0]->amortization->cents)->toBe(78849)
        ->and($installments[11]->balance->cents)->toBe(0)
        ->and(array_sum(loanCents($installments, 'amortization')))->toBe(1_000_000);

    $long = localLoan(10_000_000, 360, '0.01');

    expect($long[0]->payment->cents)->toBe(102861)
        ->and($long[359]->payment->cents)->toBe(102861);
});

it('builds SAC with a fixed amortization and the rounding residue in the last installment', function () {
    $installments = localLoan(1_000_000, 12, '0.01', LoanMethod::Sac);

    expect($installments[0]->payment->cents)->toBe(93333)
        ->and(array_unique(array_slice(loanCents($installments, 'amortization'), 0, 11)))->toBe([83333])
        ->and($installments[11]->amortization->cents)->toBe(83337)
        ->and($installments[11]->payment->cents)->toBe(84170)
        ->and($installments[11]->balance->cents)->toBe(0);
});

it('rounds half to even, like the service', function () {
    // 250 × 1% = 2,5 cents → 2 (half up would give 3).
    expect(localLoan(250, 1, '0.01')[0]->payment->cents)->toBe(252)
        // 10 × 5% = 0,5 → 0 in the 4th month of SAC 13 cents / 12x.
        ->and(loanCents(localLoan(13, 12, '0.05', LoanMethod::Sac), 'interest'))->toBe([1, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
});

it('refuses less than one cent per installment', function () {
    new LoanRequest(Money::fromCents(11), 12, '0.01', LoanMethod::Price, CarbonImmutable::parse('2027-01-31'));
})->throws(InvalidArgumentException::class);

it('splits the principal evenly without interest', function (LoanMethod $method) {
    $installments = localLoan(1000, 12, '0', $method);

    expect(array_slice(loanCents($installments, 'payment'), 0, 11))->each->toBe(83)
        ->and($installments[11]->payment->cents)->toBe(87)
        ->and(array_sum(loanCents($installments, 'interest')))->toBe(0);
})->with([LoanMethod::Price, LoanMethod::Sac]);

it('counts due dates from the first one, keeping the end of the month', function () {
    $dates = array_map(fn (LoanInstallment $i) => $i->dueDate->toDateString(), localLoan(30_000, 3, '0.01'));

    expect($dates)->toBe(['2027-01-31', '2027-02-28', '2027-03-31']);
});

it('charges the extra days of a longer first period in the first installment only', function () {
    // Contract today (01/01), first due date 89 days later: (1.01)^(89/30) − 1 on the balance.
    $installments = localLoan(1_000_000, 12, '0.01', firstDue: '2027-03-31');

    expect($installments[0]->interest->cents)->toBe(29959)
        ->and($installments[0]->payment->cents)->toBe(108808)
        ->and($installments[1]->payment->cents)->toBe(88849)
        ->and(array_sum(loanCents($installments, 'amortization')))->toBe(1_000_000);

    // Up to 30 days away it is a regular month.
    expect(localLoan(1_000_000, 12, '0.01', firstDue: '2027-01-15')[0]->interest->cents)->toBe(10000);
});

it('always amortizes the exact principal and keeps Price installments within cents of the exact PMT', function () {
    mt_srand(20261213);

    foreach (range(1, 80) as $case) {
        $term = mt_rand(1, 420);
        $cents = mt_rand($term, 50_000_000);
        $rate = '0.'.str_pad((string) mt_rand(0, 200_000), 6, '0', STR_PAD_LEFT);
        $rate = bccomp($rate, '0.2', 6) > 0 ? '0.2' : $rate;
        $method = mt_rand(0, 1) === 1 ? LoanMethod::Price : LoanMethod::Sac;

        $installments = localLoan($cents, $term, $rate, $method);
        $balances = loanCents($installments, 'balance');

        expect(array_sum(loanCents($installments, 'amortization')))->toBe($cents, "caso {$case}")
            ->and(end($balances))->toBe(0)
            ->and(min(loanCents($installments, 'amortization')))->toBeGreaterThanOrEqual(0);

        if ($method === LoanMethod::Price && bccomp($rate, '0', 6) > 0) {
            $factor = (1 + (float) $rate) ** $term;
            $pmt = $cents * (float) $rate * $factor / ($factor - 1);

            foreach ($installments as $installment) {
                expect(abs($installment->payment->cents - $pmt))->toBeLessThan(3.5, "caso {$case}, parcela {$installment->number}");
            }
        }
    }
});

it('reads the monthly rate the way people type it', function (string $typed, ?string $fraction) {
    expect(LoanRequest::rateFromPercent($typed))->toBe($fraction);
})->with([
    ['1,99', '0.0199'],
    ['1.5', '0.015'],
    ['0', '0'],
    ['0,0000', '0'],
    ['20', '0.2'],
    ['2,5%', '0.025'],
    ['0,0001', '0.000001'],
    ['20,01', null],
    ['-1', null],
    ['1,23456', null],
    ['abc', null],
    ['', null],
]);

it('re-amortizes the longest term quickly enough to run on every click', function (LoanMethod $method) {
    $simulator = new LocalLoanSimulator;
    $request = new LoanRequest(Money::fromCents(50_000_000), LoanRequest::MAX_TERM_MONTHS, '0.0199', $method, CarbonImmutable::parse('2027-03-31'));
    $simulator->simulate($request, CarbonImmutable::parse('2027-01-01')); // warm up

    $started = hrtime(true);
    $installments = $simulator->simulate($request, CarbonImmutable::parse('2027-01-01'))->installments;
    $elapsedMs = (hrtime(true) - $started) / 1e6;

    expect($installments)->toHaveCount(420)
        ->and($installments[419]->balance->cents)->toBe(0)
        ->and(array_sum(loanCents($installments, 'amortization')))->toBe(50_000_000)
        ->and($elapsedMs)->toBeLessThan(100.0);
})->with([LoanMethod::Price, LoanMethod::Sac]);
