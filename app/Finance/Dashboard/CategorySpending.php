<?php

namespace App\Finance\Dashboard;

use App\Support\Money;

final readonly class CategorySpending
{
    /**
     * @param  float  $share  part of the month's expenses, from 0 to 1
     */
    public function __construct(
        public string $name,
        public Money $spent,
        public float $share,
    ) {}
}
