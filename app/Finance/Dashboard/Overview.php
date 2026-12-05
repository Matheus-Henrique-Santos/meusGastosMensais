<?php

namespace App\Finance\Dashboard;

use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Support\Collection;

final readonly class Overview
{
    /**
     * @param  list<MonthFlow>  $cashFlow
     * @param  list<CategorySpending>  $spending
     * @param  Collection<int, Transaction>  $upcoming
     * @param  list<BalancePoint>  $trend
     */
    public function __construct(
        public Money $balance,
        public int $accountsCount,
        public Money $income,
        public Money $expenses,
        public array $cashFlow,
        public array $spending,
        public Collection $upcoming,
        public array $trend,
    ) {}

    /** Income minus expenses of the month. */
    public function result(): Money
    {
        return $this->income->subtract($this->expenses);
    }

    public function isEmpty(): bool
    {
        return $this->accountsCount === 0;
    }
}
