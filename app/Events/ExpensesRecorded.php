<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Paid expenses were written, or got a category, in these months; budgets of those months
 * may have crossed a threshold. Dispatched only after the database transaction commits.
 */
final class ExpensesRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<string>  $months  first day of each month, Y-m-d
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $months,
    ) {}
}
