<?php

namespace App\Import;

use App\Enums\TransactionType;
use App\Finance\Categorizer;
use App\Finance\Ledger;
use App\Models\Account;
use App\Models\ImportBatch;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Turns parsed statement lines into transactions of one account without ever
 * duplicating them. Every line gets an import key: the bank's FITID when the file
 * has one, otherwise a hash of date, amount, normalised description and how many
 * times that same combination already appeared in the file. Re-importing a file, or
 * an overlapping period, therefore skips what is already there, while two identical
 * purchases on the same day in one file are both kept. An entry the person deleted is
 * skipped too, so it does not come back with the next sync. New lines are categorised by
 * the person's rules (see Categorizer). One that paid a card invoice becomes a transfer to
 * the card, or just confirms the payment already recorded (see CardPayments).
 */
class StatementImporter
{
    public const MAX_LINES = 2000;

    public function __construct(private readonly Ledger $ledger) {}

    /**
     * @param  list<StatementLine>  $lines
     * @param  list<int>  $taken  entries of the other account no line may be joined with
     * @return list<PreviewRow>
     */
    public function preview(Account $account, array $lines, array $taken = []): array
    {
        if (count($lines) > self::MAX_LINES) {
            throw StatementParseError::tooManyLines(self::MAX_LINES);
        }

        $keys = self::keys($lines);

        $existing = array_flip(Transaction::query()
            ->where('account_id', $account->id)
            ->whereIn('import_key', array_unique($keys))
            ->pluck('import_key')
            ->all());

        $dismissed = array_flip(DB::table('dismissed_imports')
            ->where('account_id', $account->id)
            ->whereIn('import_key', array_unique($keys))
            ->pluck('import_key')
            ->all());

        $categorizer = Categorizer::for($account->user_id);
        $payments = new CardPayments($account);
        $rows = [];
        $seen = [];
        $joined = $taken;
        $duplicates = [];

        foreach ($lines as $index => $line) {
            $key = $keys[$index];
            $duplicates[$index] = isset($existing[$key]) || isset($dismissed[$key]) || isset($seen[$key]) || $line->amount->isZero();
            $seen[$key] = true;
        }

        // Lines of the same amount that may pay a card take their turns in the order of
        // CardPayments::claimOrder, not the order of the file: the line that names the card takes
        // the payment before a power bill of the same amount does. Only among themselves: a line
        // of another amount keeps its place, as a partial payment must not eat what the invoice
        // still owes before the line that pays all of it.
        $indexes = array_keys($lines);
        $groups = [];

        foreach ($lines as $index => $line) {
            if (! $duplicates[$index]) {
                $order = $payments->claimOrder($line);

                if ($order[0] < CardPayments::NOT_A_PAYMENT) {
                    $groups[$line->amount->cents][$index] = $order;
                }
            }
        }

        foreach ($groups as $group) {
            $places = array_keys($group);
            $turns = $places;
            usort($turns, fn (int $a, int $b): int => [$group[$a], $a] <=> [$group[$b], $b]);

            foreach ($places as $i => $place) {
                $indexes[$place] = $turns[$i];
            }
        }

        foreach ($indexes as $index) {
            $line = $lines[$index];
            $key = $keys[$index];
            $duplicate = $duplicates[$index];
            $recorded = $duplicate ? null : $payments->recorded($line);
            $payment = $duplicate || $recorded !== null ? null : $payments->cardPaid($line);
            $duplicate = $duplicate || $recorded !== null;
            $joins = match (true) {
                $duplicate => null,
                $payment !== null => $this->ledger->joinableCredit($account, $line, $payment, $joined),
                default => $this->ledger->joinableExpense($account, $line, $joined),
            };
            // A payment that would take the card's own along stays an expense if the person says no.
            $category = $duplicate || ($payment !== null && $joins === null) ? null : $categorizer->categoryFor($line->description, $line->amount, $account->id);

            if ($joins !== null) {
                $joined[] = $joins->id;
            }

            $rows[$index] = new PreviewRow($line, $key, $duplicate, $category, isset($dismissed[$key]), $recorded, $payment, $joins);
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, int>|null  $join  the lines the person confirmed to become one transfer with
     *                                         the other side already here (see PreviewRow::$joins): import
     *                                         key => id of the entry shown for it. Null for all of them;
     *                                         a sync confirms none (see importForReview).
     */
    public function import(User $user, Account $account, array $lines, string $filename, string $format, ?array $join = null): ImportBatch
    {
        return $this->write($user, $account, $lines, $filename, $format, $join)[0];
    }

    /**
     * Imports like a sync must, with nobody there to look at a preview: no payment of a card
     * invoice becomes one transfer with what the other account already has, whichever came
     * first. Returns, with the batch, the pairs that would have (payment in the card, expense of
     * the bank account), for the person to confirm later.
     *
     * @param  list<StatementLine>  $lines
     * @return array{0: ImportBatch, 1: list<array{credit: int, expense: int}>}
     */
    public function importForReview(User $user, Account $account, array $lines, string $filename, string $format): array
    {
        return $this->write($user, $account, $lines, $filename, $format, [], review: true);
    }

    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, int>|null  $join
     * @return array{0: ImportBatch, 1: list<array{credit: int, expense: int}>}
     */
    private function write(User $user, Account $account, array $lines, string $filename, string $format, ?array $join, bool $review = false): array
    {
        return DB::transaction(function () use ($user, $account, $lines, $filename, $format, $join, $review): array {
            // Each import has to see the payment that the one of the other account wrote.
            $this->ledger->lockImports($account->user_id);

            // With nobody looking, an entry that already waits with another payment stays out of
            // reach (see PendingCardJoin::taken); the person sees, and decides, what a file brings.
            $taken = $review ? PendingCardJoin::taken($account->user_id, $account->isCreditCard() ? 'expense_id' : 'credit_id') : [];
            $rows = $this->preview($account, $lines, $taken);
            $batch = new ImportBatch([
                'filename' => mb_substr($filename, 0, 255),
                'format' => $format,
                'lines_count' => count($rows),
            ]);
            $batch->user()->associate($user);
            $batch->account()->associate($account);
            $batch->save();

            [$new, $categories, $paid, $joins, $left] = [[], [], [], [], []];

            foreach ($rows as $row) {
                if (! $row->duplicate) {
                    $new[$row->key] = $row->line;
                    $categories[$row->key] = $row->categoryId;

                    // Only the entry that was shown: a sync in between may have brought a better one.
                    $joined = $row->joins !== null && ($join === null || ($join[$row->key] ?? null) === $row->joins->id);

                    if ($row->joins !== null && $joined) {
                        $joins[$row->key] = $row->joins->id;
                    } elseif ($row->joins !== null) {
                        $left[$row->key] = $row->joins->id;
                    }

                    // Left apart from the payment the card already has, the line is the expense it says.
                    if ($row->joins === null || $joined) {
                        $paid[$row->key] = $row->payment;
                    }
                } elseif ($row->recordedId !== null) {
                    $this->ledger->confirmPayment($account, $row->recordedId, $batch, $row->key);
                }
            }

            // The unique index has the last word: a concurrent import of the same file
            // makes some inserts no-ops, and the counts below reflect that.
            $imported = $this->ledger->import($user, $account, $batch, $new, array_filter($categories), array_filter($paid), $joins);

            // Lines of this file that went in as the transfer of a card payment, on either side.
            $payments = $new === [] ? 0 : Transaction::query()
                ->where('import_batch_id', $batch->id)
                ->where('type', TransactionType::Transfer)
                ->whereIn('import_key', array_map(strval(...), array_keys($new)))
                ->count();

            $batch->forceFill(['imported_count' => $imported, 'skipped_count' => count($rows) - $imported, 'payments_count' => $payments])->save();

            return [$batch, $this->pairs($account, $left)];
        });
    }

    /**
     * What each line left apart stands for, now that it is written: the payment in the card and
     * the expense of the bank account. Either side deleted since the preview has nothing to join.
     *
     * @param  array<string, int>  $left  import key of a line of this account => id of the other side
     * @return list<array{credit: int, expense: int}>
     */
    private function pairs(Account $account, array $left): array
    {
        if ($left === []) {
            return [];
        }

        $card = $account->isCreditCard();
        $written = Transaction::query()
            ->where('account_id', $account->id)
            ->whereIn('import_key', array_map(strval(...), array_keys($left)))
            ->whereNull('transfer_id')
            ->where('type', $card ? TransactionType::Income : TransactionType::Expense)
            ->pluck('id', 'import_key');
        $others = array_flip(Transaction::query()->whereKey(array_values($left))->whereNull('transfer_id')->sharedLock()->pluck('id')->all());
        $pairs = [];

        foreach ($left as $key => $other) {
            if (isset($written[(string) $key], $others[$other])) {
                $pairs[] = $card
                    ? ['credit' => (int) $written[(string) $key], 'expense' => $other]
                    : ['credit' => $other, 'expense' => (int) $written[(string) $key]];
            }
        }

        return $pairs;
    }

    /**
     * @param  list<StatementLine>  $lines
     * @return list<string>
     */
    public static function keys(array $lines): array
    {
        $occurrences = [];

        return array_map(function (StatementLine $line) use (&$occurrences): string {
            if ($line->externalId !== null && $line->externalId !== '') {
                return 'f:'.hash('sha256', $line->externalId);
            }

            $base = $line->date->toDateString().'|'.$line->amount->cents.'|'.Text::normalize($line->description);
            $occurrences[$base] = ($occurrences[$base] ?? 0) + 1;

            return 'h:'.hash('sha256', $base.'|'.$occurrences[$base]);
        }, $lines);
    }
}
