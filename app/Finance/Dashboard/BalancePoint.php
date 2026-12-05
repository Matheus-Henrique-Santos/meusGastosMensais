<?php

namespace App\Finance\Dashboard;

use App\Support\Money;
use Carbon\CarbonImmutable;

final readonly class BalancePoint
{
    public function __construct(
        public CarbonImmutable $day,
        public Money $balance,
    ) {}
}
