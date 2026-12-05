<?php

namespace App\Finance;

use App\Models\SavingsGoal;
use App\Models\SavingsGoalContribution;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Progress of every goal of a person in three queries: the goals, the account
 * balances and the contribution sums. A goal tied to an account follows that
 * account's balance, so a transfer into it is a contribution with nothing else to do.
 */
class GoalProgress
{
    public function __construct(private readonly AccountBalances $balances) {}

    /**
     * @return Collection<int, GoalStatus>
     */
    public function for(User $user, ?CarbonImmutable $today = null): Collection
    {
        $today ??= CarbonImmutable::today();

        $goals = SavingsGoal::query()
            ->where('user_id', $user->id)
            ->with('account:id,name')
            ->orderByRaw('due_on is null')
            ->orderBy('due_on')
            ->orderBy('name')
            ->get();

        if ($goals->isEmpty()) {
            return collect();
        }

        $balances = $goals->contains(fn (SavingsGoal $goal): bool => $goal->account_id !== null) ? $this->balances->for($user) : [];

        /** @var array<int, int> $contributed */
        $contributed = SavingsGoalContribution::query()
            ->whereIn('savings_goal_id', $goals->whereNull('account_id')->modelKeys())
            ->groupBy('savings_goal_id')
            ->selectRaw('savings_goal_id, sum(amount) as total')
            ->toBase()
            ->pluck('total', 'savings_goal_id')
            ->map(fn (mixed $cents): int => (int) $cents)
            ->all();

        return $goals->map(fn (SavingsGoal $goal): GoalStatus => new GoalStatus(
            $goal,
            $goal->account_id !== null
                ? ($balances[$goal->account_id] ?? Money::zero())
                : Money::fromCents($contributed[$goal->id] ?? 0),
            $today,
        ));
    }
}
