<?php

namespace App\Actions;

use App\Finance\BudgetMonitor;
use App\Models\Budget;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Starts a month from the previous one: every budget of last month that this month does
 * not have yet is copied with the same amount. Budgets already set are left alone.
 */
class CopyBudgets
{
    public function __construct(private readonly BudgetMonitor $monitor) {}

    /**
     * @return int how many budgets were created
     */
    public function handle(User $user, CarbonImmutable $month): int
    {
        $month = $month->startOfMonth();
        $now = now();

        $rows = $user->budgets()
            ->whereDate('month', $month->subMonthNoOverflow()->toDateString())
            ->get(['category_id', 'amount'])
            ->map(fn (Budget $budget): array => [
                'user_id' => $user->id,
                'category_id' => $budget->category_id,
                'month' => $month->toDateString(),
                'amount' => $budget->amount->cents,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->all();

        $created = $rows === [] ? 0 : Budget::query()->insertOrIgnore($rows);

        // Spending may already be past a threshold of the copied amounts.
        if ($created > 0) {
            $this->monitor->check($user, $month);
        }

        return $created;
    }
}
