<?php

namespace App\Finance;

use App\Models\Budget;
use App\Support\Money;

/**
 * A budget next to what was actually spent: paid expenses of the month in its category
 * and, for a parent category, in its subcategories.
 */
final readonly class BudgetLine
{
    public function __construct(
        public Budget $budget,
        public Money $spent,
    ) {}

    public function planned(): Money
    {
        return $this->budget->amount;
    }

    public function remaining(): Money
    {
        return $this->planned()->subtract($this->spent);
    }

    /** Whole percentage spent, rounded down (79,9% is still 79). */
    public function percent(): int
    {
        return intdiv($this->spent->cents * 100, max(1, $this->planned()->cents));
    }

    public function reached(int $threshold): bool
    {
        return $this->spent->cents * 100 >= $this->planned()->cents * $threshold;
    }

    /**
     * ok below 80%, warning from 80%, over from 100%.
     */
    public function status(): string
    {
        return match (true) {
            $this->reached(100) => 'over',
            $this->reached(80) => 'warning',
            default => 'ok',
        };
    }
}
