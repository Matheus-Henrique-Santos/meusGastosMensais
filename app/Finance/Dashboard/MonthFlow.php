<?php

namespace App\Finance\Dashboard;

use Carbon\CarbonImmutable;

/**
 * Paid income and expenses of one month, both in positive cents.
 */
final readonly class MonthFlow
{
    public function __construct(
        public CarbonImmutable $month,
        public int $income,
        public int $expenses,
    ) {}
}
