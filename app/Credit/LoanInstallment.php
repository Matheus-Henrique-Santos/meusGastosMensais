<?php

namespace App\Credit;

use App\Support\Money;
use Carbon\CarbonImmutable;

final readonly class LoanInstallment
{
    public function __construct(
        public int $number,
        public CarbonImmutable $dueDate,
        public Money $payment,
        public Money $interest,
        public Money $amortization,
        public Money $balance,
    ) {}
}
