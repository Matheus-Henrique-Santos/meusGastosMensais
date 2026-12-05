<?php

namespace App\Finance;

use App\Support\Money;

/**
 * Totals of a filtered month. Transfers move money between the user's own accounts,
 * so they count in neither income nor expenses.
 */
final readonly class MonthlySummary
{
    public function __construct(
        public Money $income,
        public Money $expenses,
        public int $pendingCount,
    ) {}

    /** Income minus expenses (expenses are stored negative). */
    public function result(): Money
    {
        return $this->income->add($this->expenses);
    }
}
