<?php

namespace App\Finance;

use App\Enums\TransactionType;
use App\Events\ExpensesRecorded;
use App\Import\Text;
use App\Models\CategorizationRule;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * Picks a category for an entry from the user's rules. The first matching rule wins,
 * in this order: higher priority, then the more specific text (longer "contains"),
 * then the older rule — so the outcome never depends on how the database happens to
 * return rows. Only entries without a category are ever touched: a category the
 * person chose by hand is never overwritten.
 */
final class Categorizer
{
    /**
     * @param  Collection<int, CategorizationRule>  $rules  in the order they are tried
     */
    private function __construct(private readonly int $userId, private readonly Collection $rules) {}

    public static function for(User|int $user): self
    {
        $userId = $user instanceof User ? $user->id : $user;

        $rules = CategorizationRule::query()->where('user_id', $userId)->with('category:id,kind')->get();

        return new self($userId, self::inOrder($rules));
    }

    /**
     * The order rules are tried in, also used to list them.
     *
     * @param  Collection<int, CategorizationRule>  $rules
     * @return Collection<int, CategorizationRule>
     */
    public static function inOrder(Collection $rules): Collection
    {
        return $rules
            ->sort(fn (CategorizationRule $a, CategorizationRule $b) => [$b->priority, mb_strlen(Text::normalize($b->contains)), $a->id]
                <=> [$a->priority, mb_strlen(Text::normalize($a->contains)), $b->id])
            ->values();
    }

    public function categoryFor(string $description, Money $amount, int $accountId): ?int
    {
        if ($amount->isZero()) {
            return null;
        }

        $normalized = Text::normalize($description);

        return $this->rules->first(fn (CategorizationRule $rule) => $rule->matches($normalized, $amount, $accountId))?->category_id;
    }

    /**
     * Categorises the user's income and expenses that still have no category.
     * Returns how many were categorised. Budgets count by category, so the months of the
     * expenses that got one are checked again.
     */
    public function applyToUncategorized(): int
    {
        if ($this->rules->isEmpty()) {
            return 0;
        }

        $changed = 0;
        /** @var BaseCollection<string, true> $months */
        $months = new BaseCollection;

        Transaction::query()
            ->where('user_id', $this->userId)
            ->whereNull('category_id')
            // A refund credit mirrors its purchase; a rule never re-files it.
            ->whereNull('refund_of')
            ->whereIn('type', [TransactionType::Income, TransactionType::Expense])
            ->select(['id', 'account_id', 'amount', 'description', 'type', 'paid', 'occurred_on'])
            ->chunkById(500, function (Collection $transactions) use (&$changed, $months): void {
                $byCategory = [];

                foreach ($transactions as $transaction) {
                    /** @var Transaction $transaction */
                    $category = $this->categoryFor($transaction->description, $transaction->amount, $transaction->account_id);

                    if ($category !== null) {
                        $byCategory[$category][] = $transaction->id;

                        if ($transaction->paid && $transaction->type === TransactionType::Expense) {
                            $months->put($transaction->occurred_on->format('Y-m-01'), true);
                        }
                    }
                }

                foreach ($byCategory as $category => $ids) {
                    // Re-checking the null keeps a category set meanwhile by the person.
                    $changed += Transaction::query()->whereKey($ids)->whereNull('category_id')->update(['category_id' => $category]);
                }
            });

        if ($months->isNotEmpty()) {
            ExpensesRecorded::dispatch($this->userId, $months->keys()->all());
        }

        return $changed;
    }
}
