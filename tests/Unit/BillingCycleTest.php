<?php

use App\Finance\BillingCycle;
use Carbon\CarbonImmutable;

it('puts a purchase on the invoice that closes next, the closing day itself already on the following one', function (string $date, string $invoice) {
    expect((new BillingCycle(closingDay: 3, dueDay: 10))->invoiceMonthFor(CarbonImmutable::parse($date))->toDateString())->toBe($invoice);
})->with([
    'before closing' => ['2026-12-02', '2026-12-01'],
    'on the closing day' => ['2026-12-03', '2027-01-01'],
    'after closing' => ['2026-12-20', '2027-01-01'],
    'end of year' => ['2026-12-31 23:59', '2027-01-01'],
]);

it('clamps closing and due days to short months', function () {
    $cycle = new BillingCycle(closingDay: 30, dueDay: 31);

    expect($cycle->closingOn(CarbonImmutable::parse('2027-02-01'))->toDateString())->toBe('2027-02-28')
        ->and($cycle->dueOn(CarbonImmutable::parse('2027-02-01'))->toDateString())->toBe('2027-02-28')
        ->and($cycle->invoiceMonthFor(CarbonImmutable::parse('2027-02-28'))->toDateString())->toBe('2027-03-01')
        ->and($cycle->invoiceMonthFor(CarbonImmutable::parse('2027-02-27'))->toDateString())->toBe('2027-02-01');
});

it('makes the invoice due the same month when the due day comes after closing, otherwise the next', function () {
    expect((new BillingCycle(3, 10))->dueOn(CarbonImmutable::parse('2026-12-01'))->toDateString())->toBe('2026-12-10')
        ->and((new BillingCycle(25, 5))->dueOn(CarbonImmutable::parse('2026-12-01'))->toDateString())->toBe('2027-01-05');
});
