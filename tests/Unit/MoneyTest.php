<?php

use App\Support\Money;

it('parses amounts typed in Brazilian notation', function (string $input, int $cents) {
    expect(Money::parse($input)->cents)->toBe($cents);
})->with([
    ['1.234,56', 123456],
    ['1234,56', 123456],
    ['12,5', 1250],
    ['12', 1200],
    ['0,07', 7],
    ['R$ 1.234,56', 123456],
    [' r$12,00 ', 1200],
    ['1.234', 123400],
    ['1.234.567,89', 123456789],
    ['19.90', 1990],
    ['-80,00', -8000],
    ['-R$ 1.000,10', -100010],
    ['R$ -1.000,10', -100010],
]);

it('rejects what is not an amount', function (string $input) {
    expect(Money::tryParse($input))->toBeNull();
})->with(['', 'abc', '12,345', '1,2,3', '--5', '1.23.4', '12.', ',50', '1 2 3 4 5 6 7 8 9 0 1 2 3 4 5 6 7']);

it('formats back to what the user typed', function (int $cents, string $formatted, string $input) {
    $money = Money::fromCents($cents);

    expect($money->format())->toBe($formatted)
        ->and($money->toInput())->toBe($input)
        ->and(Money::parse($money->toInput())->equals($money))->toBeTrue();
})->with([
    [123456, 'R$ 1.234,56', '1.234,56'],
    [5, 'R$ 0,05', '0,05'],
    [0, 'R$ 0,00', '0,00'],
    [-8000, '-R$ 80,00', '-80,00'],
    [-1, '-R$ 0,01', '-0,01'],
]);

it('formats the largest supported amount without float rounding', function () {
    expect(Money::fromCents(Money::MAX_CENTS - 1)->format())->toBe('R$ 9.999.999.999.999,99')
        ->and(Money::fromCents(-Money::MAX_CENTS)->format())->toBe('-R$ 10.000.000.000.000,00');
});

it('refuses amounts outside the supported range', function () {
    expect(fn () => Money::fromCents(Money::MAX_CENTS + 1))->toThrow(InvalidArgumentException::class)
        ->and(Money::tryParse('100.000.000.000.000,00'))->toBeNull();
});

it('does arithmetic in cents', function () {
    $a = Money::parse('10,10');
    $b = Money::parse('0,20');

    expect($a->add($b)->cents)->toBe(1030)
        ->and($b->subtract($a)->cents)->toBe(-990)
        ->and($a->negate()->format())->toBe('-R$ 10,10')
        ->and(Money::zero()->isZero())->toBeTrue()
        ->and($a->isNegative())->toBeFalse()
        ->and(json_encode($a))->toBe('{"cents":1010,"formatted":"R$ 10,10"}');
});
