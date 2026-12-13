<?php

namespace App\Credit;

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The person's usual monthly income: paid income of the last full months, averaged over
 * the months that had any (someone who started last month is not a third as rich).
 * Transfers are not income, and neither are credits on a credit card (refunds, payments
 * read from a card statement). The simulator starts from this number and the person
 * adjusts it (adding a partner's income, for instance).
 */
final class MonthlyIncome
{
    public const MONTHS = 3;

    public function average(User $user, ?CarbonImmutable $today = null): ?Money
    {
        $month = ($today ?? CarbonImmutable::today())->startOfMonth();

        $byMonth = Transaction::query()
            ->where('transactions.user_id', $user->id)
            ->where('transactions.paid', true)
            ->where('transactions.type', TransactionType::Income->value)
            ->whereBetween('transactions.occurred_on', [$month->subMonths(self::MONTHS)->toDateString(), $month->subDay()->toDateString()])
            ->whereHas('account', fn ($accounts) => $accounts->where('type', '!=', AccountType::CreditCard->value))
            ->get(['occurred_on', 'amount'])
            ->groupBy(fn (Transaction $transaction) => $transaction->occurred_on->format('Y-m'))
            ->map(fn ($rows) => $rows->sum(fn (Transaction $transaction) => $transaction->amount->cents))
            ->filter(fn (int $cents) => $cents > 0);

        return $byMonth->isEmpty() ? null : Money::fromCents(intdiv((int) $byMonth->sum(), $byMonth->count()));
    }
}
