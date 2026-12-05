<?php

namespace App\Finance;

use App\Models\Budget;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sends the 80% and 100% alerts of a month's budgets. Each threshold is claimed with an
 * insert on a unique index, so it goes out once per budget even when entries are saved
 * concurrently; crossing both at once sends only the higher one.
 */
final class BudgetMonitor
{
    /**
     * @return int how many alerts were sent
     */
    public function check(User $user, CarbonImmutable $month): int
    {
        $sent = 0;

        foreach (BudgetReport::for($user, $month) as $line) {
            $claimed = array_filter(
                Budget::THRESHOLDS,
                fn (int $threshold): bool => $line->reached($threshold) && DB::table('budget_alerts')->insertOrIgnore([
                    'budget_id' => $line->budget->id,
                    'threshold' => $threshold,
                    'created_at' => now(),
                ]) === 1,
            );

            if ($claimed === []) {
                continue;
            }

            $user->notify(new BudgetThresholdReached(
                category: $line->budget->category->fullName(),
                month: $line->budget->month->format('Y-m'),
                threshold: max($claimed),
                spentCents: $line->spent->cents,
                plannedCents: $line->planned()->cents,
            ));
            $sent++;
        }

        return $sent;
    }

    /**
     * After the planned amount changes, forgets the thresholds the budget no longer
     * reaches, so raising it and then overspending again alerts again.
     */
    public function rearm(User $user, Budget $budget): void
    {
        $line = BudgetReport::for($user, CarbonImmutable::parse($budget->month))
            ->first(fn (BudgetLine $line): bool => $line->budget->id === $budget->id);

        $unreached = array_values(array_filter(
            Budget::THRESHOLDS,
            fn (int $threshold): bool => $line === null || ! $line->reached($threshold),
        ));

        DB::table('budget_alerts')->where('budget_id', $budget->id)->whereIn('threshold', $unreached)->delete();
    }
}
