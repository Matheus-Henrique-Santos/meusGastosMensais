<?php

namespace App\Finance;

use App\Enums\TransactionType;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The month's budgets with what was spent against each, in three queries whatever the
 * number of budgets. Only paid expenses count: a pending bill is not money spent yet.
 * Transfers (including credit card payments) have no category and never count.
 */
final class BudgetReport
{
    /**
     * @return Collection<int, BudgetLine> ordered by category name
     */
    public static function for(User $user, CarbonImmutable $month): Collection
    {
        $month = $month->startOfMonth();

        $budgets = Budget::query()
            ->where('user_id', $user->id)
            ->whereDate('month', $month->toDateString())
            ->with(['category:id,user_id,parent_id,name,kind', 'category.parent:id,name'])
            ->get()
            ->sortBy(fn (Budget $budget): string => mb_strtolower($budget->category->fullName()))
            ->values();

        if ($budgets->isEmpty()) {
            return collect();
        }

        $budgeted = $budgets->pluck('category_id')->all();

        /** @var Collection<int, int> $parentOf subcategory id => parent id */
        $parentOf = Category::query()
            ->whereIn('parent_id', $budgeted)
            ->pluck('parent_id', 'id')
            ->map(fn (mixed $id): int => (int) $id);

        /** @var array<int, int> $spentBy category id => cents spent (positive) */
        $spentBy = Transaction::query()
            ->where('user_id', $user->id)
            ->where('type', TransactionType::Expense->value)
            ->where('paid', true)
            ->whereBetween('occurred_on', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->whereIn('category_id', [...$budgeted, ...$parentOf->keys()->all()])
            ->groupBy('category_id')
            ->selectRaw('category_id, -sum(amount) as spent')
            ->pluck('spent', 'category_id')
            ->map(fn (mixed $cents): int => (int) $cents)
            ->all();

        return $budgets->map(function (Budget $budget) use ($spentBy, $parentOf): BudgetLine {
            $cents = $spentBy[$budget->category_id] ?? 0;

            foreach ($parentOf as $child => $parent) {
                if ($parent === $budget->category_id) {
                    $cents += $spentBy[$child] ?? 0;
                }
            }

            // Refunds lower the month's spending, but never below nothing spent.
            return new BudgetLine($budget, Money::fromCents(max(0, $cents)));
        });
    }
}
