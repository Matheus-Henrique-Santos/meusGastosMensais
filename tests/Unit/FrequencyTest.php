<?php

use App\Enums\Frequency;
use Carbon\CarbonImmutable;

function dates(array $list): array
{
    return array_map(fn (CarbonImmutable $date): string => $date->toDateString(), $list);
}

it('keeps a bill on the 31st on the last day of short months, then back on the 31st', function () {
    $anchor = CarbonImmutable::parse('2027-01-31');

    expect(dates(Frequency::Monthly->between($anchor, CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-05-31'))))
        ->toBe(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'])
        ->and(Frequency::Monthly->occurrence(CarbonImmutable::parse('2028-01-31'), 1)->toDateString())->toBe('2028-02-29');
});

it('repeats weekly and yearly from the anchor', function () {
    expect(dates(Frequency::Weekly->between(CarbonImmutable::parse('2026-12-07'), CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-31'))))
        ->toBe(['2026-12-14', '2026-12-21', '2026-12-28'])
        ->and(dates(Frequency::Yearly->between(CarbonImmutable::parse('2028-02-29'), CarbonImmutable::parse('2028-01-01'), CarbonImmutable::parse('2030-12-31'))))
        ->toBe(['2028-02-29', '2029-02-28', '2030-02-28']);
});

it('starts far from the anchor without missing an occurrence', function () {
    $anchor = CarbonImmutable::parse('2020-03-31');

    expect(dates(Frequency::Monthly->between($anchor, CarbonImmutable::parse('2026-11-30'), CarbonImmutable::parse('2027-01-05'))))
        ->toBe(['2026-11-30', '2026-12-31'])
        ->and(Frequency::Monthly->between($anchor, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-11-01')))->toBe([]);
});

it('describes the schedule in Portuguese', function () {
    expect(Frequency::Monthly->describe(CarbonImmutable::parse('2026-12-10')))->toBe('Todo dia 10')
        ->and(Frequency::Monthly->describe(CarbonImmutable::parse('2026-12-31')))->toBe('Todo dia 31 (ou o último dia do mês)')
        ->and(Frequency::Weekly->describe(CarbonImmutable::parse('2026-12-07')))->toBe('Toda segunda-feira')
        ->and(Frequency::Weekly->describe(CarbonImmutable::parse('2026-12-05')))->toBe('Todo sábado')
        ->and(Frequency::Yearly->describe(CarbonImmutable::parse('2027-03-05')))->toBe('Todo ano em 05/03');
});
