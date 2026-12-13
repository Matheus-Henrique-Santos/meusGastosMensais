<?php

namespace App\Credit;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The person's usual monthly income: paid income of the last full months, averaged.
 * Transfers between their own accounts are not income. The simulator starts from this
 * number and the person adjusts it (adding a partner's income, for instance).
 */
final class MonthlyIncome
{
    public const MONTHS = 3;

    public function average(User $user, ?CarbonImmutable $today = null): ?Money
    {
        $month = ($today ?? CarbonImmutable::today())->startOfMonth();

        $total = (int) Transaction::query()
            ->where('user_id', $user->id)
            ->where('paid', true)
            ->where('type', TransactionType::Income->value)
            ->whereBetween('occurred_on', [$month->subMonths(self::MONTHS)->toDateString(), $month->subDay()->toDateString()])
            ->sum('amount');

        return $total > 0 ? Money::fromCents(intdiv($total, self::MONTHS)) : null;
    }
}
