<?php

namespace App\Credit;

use App\Support\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the person wants to borrow. The monthly rate is a decimal fraction kept as text
 * ("0.0199" = 1,99% a.m.), so it reaches the calculation (and motor-credito) exactly.
 */
final readonly class LoanRequest
{
    public const MAX_TERM_MONTHS = 420;

    /** 20% a.m., the highest rate motor-credito accepts. */
    public const MAX_MONTHLY_RATE = '0.2';

    public function __construct(
        public Money $principal,
        public int $termMonths,
        public string $monthlyRate,
        public LoanMethod $method,
        public CarbonImmutable $firstDueDate,
        // motor-credito only: IOF financed in the installments (true) or paid up front.
        public bool $financeIof = true,
    ) {
        // At least 1 cent per installment, like motor-credito (too_small_for_term).
        if ($termMonths < 1 || $termMonths > self::MAX_TERM_MONTHS || $principal->cents < $termMonths) {
            throw new InvalidArgumentException('Loan principal or term out of range.');
        }

        if (preg_match('/^0(\.\d{1,10})?$/', $monthlyRate) !== 1 || bccomp($monthlyRate, self::MAX_MONTHLY_RATE, 10) > 0) {
            throw new InvalidArgumentException("Monthly rate [{$monthlyRate}] is not a fraction between 0 and 0.2.");
        }
    }

    /**
     * "1,99" (percent a month, as people type it) → "0.0199". Null when it is not a
     * percentage with up to 4 decimals between 0 and 20.
     */
    public static function rateFromPercent(string $percent): ?string
    {
        $percent = str_replace(',', '.', trim(str_replace('%', '', $percent)));

        if (preg_match('/^\d{1,2}(\.\d{1,4})?$/', $percent) !== 1 || bccomp($percent, '20', 4) > 0) {
            return null;
        }

        $fraction = rtrim(rtrim(bcdiv($percent, '100', 6), '0'), '.');

        return $fraction === '' || $fraction === '0' ? '0' : $fraction;
    }
}
