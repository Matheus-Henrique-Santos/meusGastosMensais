<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Query\JoinClause;

/**
 * Current balance of each account: opening balance plus every paid transaction,
 * computed in one aggregate query. Nothing is stored, so nothing drifts.
 */
class AccountBalances
{
    /**
     * @return array<int, Money> keyed by account id
     */
    public function for(User $user): array
    {
        return Account::query()
            ->where('accounts.user_id', $user->id)
            ->leftJoin('transactions', function (JoinClause $join): void {
                $join->on('transactions.account_id', '=', 'accounts.id')->where('transactions.paid', '=', true);
            })
            ->groupBy('accounts.id', 'accounts.opening_balance')
            ->selectRaw('accounts.id, accounts.opening_balance + coalesce(sum(transactions.amount), 0) as balance')
            ->toBase()
            ->pluck('balance', 'id')
            ->map(fn (mixed $cents): Money => Money::fromCents((int) $cents))
            ->all();
    }
}
