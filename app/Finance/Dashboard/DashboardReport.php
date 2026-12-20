<?php

namespace App\Finance\Dashboard;

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Import\Text;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything the overview shows, in a fixed number of aggregate queries whatever the
 * number of entries. Income and expenses are paid entries only, and transfers
 * (including card payments) count in neither. Credits on a card are not income either: its
 * invoice being paid counts in neither, a purchase given back lowers the expenses. The balance is that of the accounts
 * where money actually is: card debt and archived accounts stay out.
 */
final class DashboardReport
{
    public const MONTHS = 6;

    public const TREND_DAYS = 30;

    public const TOP_CATEGORIES = 6;

    public const UPCOMING_DAYS = 7;

    public const UPCOMING_LIMIT = 8;

    public function __construct(private readonly AccountBalances $balances) {}

    public function for(User $user, ?CarbonImmutable $today = null): Overview
    {
        $today ??= CarbonImmutable::today();
        $month = $today->startOfMonth();

        $accounts = Account::query()
            ->where('user_id', $user->id)
            ->whereNull('archived_at')
            ->where('type', '!=', AccountType::CreditCard->value)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $balances = $this->balances->for($user);
        $total = array_sum(array_map(fn (int $id): int => ($balances[$id] ?? Money::zero())->cents, $accounts));

        $cashFlow = $this->cashFlow($user, $month);
        $current = $cashFlow[count($cashFlow) - 1];

        return new Overview(
            balance: Money::fromCents($total),
            accountsCount: count($accounts),
            income: Money::fromCents($current->income),
            expenses: Money::fromCents($current->expenses),
            cashFlow: $cashFlow,
            spending: $this->spending($user, $month),
            upcoming: $this->upcoming($user, $today),
            trend: $this->trend($user, $accounts, $total, $today),
        );
    }

    /**
     * @return list<MonthFlow> oldest first, ending with the current month
     */
    private function cashFlow(User $user, CarbonImmutable $month): array
    {
        $first = $month->subMonths(self::MONTHS - 1);
        $cardCredit = sprintf(
            "case when transactions.type = '%s' and accounts.type = '%s' then transactions.description end",
            TransactionType::Income->value,
            AccountType::CreditCard->value,
        );

        $rows = Transaction::query()
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.user_id', $user->id)
            ->where('transactions.paid', true)
            ->whereIn('transactions.type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->whereBetween('transactions.occurred_on', [$first->toDateString(), $month->endOfMonth()->toDateString()])
            ->groupBy('transactions.occurred_on', 'transactions.type')
            ->groupByRaw($cardCredit)
            ->selectRaw("transactions.occurred_on, transactions.type, {$cardCredit} as card_credit, sum(transactions.amount) as total")
            ->toBase()
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            if ($row->card_credit !== null && Text::isInvoicePayment((string) $row->card_credit)) {
                continue;
            }

            $key = substr((string) $row->occurred_on, 0, 7);
            $type = $row->card_credit !== null ? TransactionType::Expense->value : (string) $row->type;
            $totals[$key][$type] = ($totals[$key][$type] ?? 0) + (int) $row->total;
        }

        $flows = [];

        for ($at = $first; $at->lte($month); $at = $at->addMonth()) {
            $key = $at->format('Y-m');
            $flows[] = new MonthFlow(
                $at,
                $totals[$key][TransactionType::Income->value] ?? 0,
                -($totals[$key][TransactionType::Expense->value] ?? 0),
            );
        }

        return $flows;
    }

    /**
     * Paid expenses of the month by top-level category (subcategories add up into their
     * parent), the largest first, with everything past the top few as "Outras".
     *
     * @return list<CategorySpending>
     */
    private function spending(User $user, CarbonImmutable $month): array
    {
        $spent = Transaction::query()
            ->where('user_id', $user->id)
            ->where('paid', true)
            ->where('type', TransactionType::Expense->value)
            ->whereBetween('occurred_on', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->groupBy('category_id')
            ->selectRaw('category_id, -sum(amount) as spent')
            ->toBase()
            ->get();

        if ($spent->isEmpty()) {
            return [];
        }

        $categories = Category::query()
            ->where('user_id', $user->id)
            ->get(['id', 'parent_id', 'name'])
            ->keyBy('id');

        $byTop = [];

        foreach ($spent as $row) {
            $category = $row->category_id === null ? null : $categories->get((int) $row->category_id);

            if ($category !== null && $category->parent_id !== null) {
                $category = $categories->get($category->parent_id);
            }

            $name = $category->name ?? 'Sem categoria';
            $byTop[$name] = ($byTop[$name] ?? 0) + (int) $row->spent;
        }

        arsort($byTop);
        $total = array_sum($byTop);
        $lines = [];
        $others = 0;

        foreach ($byTop as $name => $cents) {
            if (count($lines) < self::TOP_CATEGORIES) {
                $lines[] = new CategorySpending((string) $name, Money::fromCents($cents), $total > 0 ? $cents / $total : 0.0);
            } else {
                $others += $cents;
            }
        }

        if ($others > 0) {
            $lines[] = new CategorySpending('Outras', Money::fromCents($others), $others / $total);
        }

        return $lines;
    }

    /**
     * Pending entries due in the next days, overdue ones included, the oldest first.
     *
     * @return Collection<int, Transaction>
     */
    private function upcoming(User $user, CarbonImmutable $today): Collection
    {
        return Transaction::query()
            ->where('user_id', $user->id)
            ->where('paid', false)
            ->where(fn ($query) => $query->whereNull('transfer_id')->orWhere('amount', '<', 0))
            ->whereDate('occurred_on', '<=', $today->addDays(self::UPCOMING_DAYS)->toDateString())
            ->with('account:id,name')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->limit(self::UPCOMING_LIMIT)
            ->get();
    }

    /**
     * Balance at the end of each of the last days: today's balance minus whatever was
     * paid after that day. Future-dated paid entries are already in today's balance,
     * so they are taken out of every point alike.
     *
     * @param  list<int>  $accounts
     * @return list<BalancePoint> oldest first, ending today
     */
    private function trend(User $user, array $accounts, int $total, CarbonImmutable $today): array
    {
        $first = $today->subDays(self::TREND_DAYS - 1);

        $daily = $accounts === [] ? collect() : Transaction::query()
            ->where('user_id', $user->id)
            ->where('paid', true)
            ->whereIn('account_id', $accounts)
            ->whereDate('occurred_on', '>', $first->toDateString())
            ->groupBy('occurred_on')
            ->selectRaw('occurred_on, sum(amount) as total')
            ->toBase()
            ->get();

        $byDay = [];

        foreach ($daily as $row) {
            $byDay[substr((string) $row->occurred_on, 0, 10)] = (int) $row->total;
        }

        $after = array_sum(array_filter($byDay, fn (string $day): bool => $day > $today->toDateString(), ARRAY_FILTER_USE_KEY));
        $balance = $total - $after;
        $points = [];

        for ($day = $today; $day->gte($first); $day = $day->subDay()) {
            $points[] = new BalancePoint($day, Money::fromCents($balance));
            $balance -= $byDay[$day->toDateString()] ?? 0;
        }

        return array_reverse($points);
    }
}
