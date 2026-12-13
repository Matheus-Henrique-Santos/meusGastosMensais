<?php

namespace App\Credit;

use App\Support\Money;

/**
 * A repayment schedule. IOF and CET only come from motor-credito: the local calculation
 * has neither (null), and the screen says so.
 */
final readonly class LoanSimulation
{
    /**
     * @param  list<LoanInstallment>  $installments  never empty
     */
    public function __construct(
        public array $installments,
        public Money $financed,
        public ?Money $iof = null,
        public ?Money $released = null,
        public ?string $cetMonthly = null,
        public ?string $cetYearly = null,
        public bool $fromService = false,
        // motor-credito was the driver but did not answer: this is the local calculation.
        public bool $fellBack = false,
    ) {}

    public function totalPaid(): Money
    {
        return Money::fromCents(array_sum(array_map(fn (LoanInstallment $i) => $i->payment->cents, $this->installments)));
    }

    public function totalInterest(): Money
    {
        return Money::fromCents(array_sum(array_map(fn (LoanInstallment $i) => $i->interest->cents, $this->installments)));
    }

    /** The heaviest month: the first one in SAC, or with interest of a longer first period. */
    public function largestPayment(): Money
    {
        return Money::fromCents(max(array_map(fn (LoanInstallment $i) => $i->payment->cents, $this->installments)));
    }

    /**
     * Share of the monthly income the heaviest installment takes (0.25 = 25%); null
     * without an income to compare with.
     */
    public function commitment(?Money $income): ?float
    {
        return $income === null || $income->cents <= 0 ? null : $this->largestPayment()->cents / $income->cents;
    }
}
