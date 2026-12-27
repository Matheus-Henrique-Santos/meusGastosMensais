<?php

namespace App\Import;

use App\Enums\TransactionType;
use App\Finance\Categorizer;
use App\Finance\Ledger;
use App\Models\Account;
use App\Models\ImportBatch;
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
     * @return list<PreviewRow>
     */
    public function preview(Account $account, array $lines): array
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
        $joined = [];

        foreach ($lines as $index => $line) {
            $key = $keys[$index];
            $duplicate = isset($existing[$key]) || isset($dismissed[$key]) || isset($seen[$key]) || $line->amount->isZero();
            $recorded = $duplicate ? null : $payments->recorded($line);
            $payment = $duplicate || $recorded !== null ? null : $payments->cardPaid($line);
            $duplicate = $duplicate || $recorded !== null;
            $category = $duplicate || $payment !== null ? null : $categorizer->categoryFor($line->description, $line->amount, $account->id);
            $joins = $duplicate ? null : $this->ledger->joinableExpense($account, $line, $joined);

            if ($joins !== null) {
                $joined[] = $joins->id;
            }

            $rows[] = new PreviewRow($line, $key, $duplicate, $category, isset($dismissed[$key]), $recorded, $payment, $joins);
            $seen[$key] = true;
        }

        return $rows;
    }

    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, int>|null  $join  the card payments the person confirmed to take an expense
     *                                         of the bank account along: import key => id of the expense
     *                                         shown for it (see PreviewRow::$joins). Null for all of
     *                                         them; a sync confirms none (see importForReview).
     */
    public function import(User $user, Account $account, array $lines, string $filename, string $format, ?array $join = null): ImportBatch
    {
        return $this->write($user, $account, $lines, $filename, $format, $join)[0];
    }

    /**
     * Imports like a sync must, with nobody there to look at a preview: no card payment takes
     * an expense of a bank account along. Returns, with the batch, the ones that would have
     * (import key of the payment => id of the expense), for the person to confirm later.
     *
     * @param  list<StatementLine>  $lines
     * @return array{0: ImportBatch, 1: array<string, int>}
     */
    public function importForReview(User $user, Account $account, array $lines, string $filename, string $format): array
    {
        return $this->write($user, $account, $lines, $filename, $format, []);
    }

    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, int>|null  $join
     * @return array{0: ImportBatch, 1: array<string, int>}
     */
    private function write(User $user, Account $account, array $lines, string $filename, string $format, ?array $join): array
    {
        return DB::transaction(function () use ($user, $account, $lines, $filename, $format, $join): array {
            // Each import has to see the payment that the one of the other account wrote.
            $this->ledger->lockImports($account->user_id);

            $rows = $this->preview($account, $lines);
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
                    $paid[$row->key] = $row->payment;

                    // Only the expense that was shown: a sync in between may have brought a better one.
                    if ($row->joins !== null && ($join === null || ($join[$row->key] ?? null) === $row->joins->id)) {
                        $joins[$row->key] = $row->joins->id;
                    } elseif ($row->joins !== null) {
                        $left[$row->key] = $row->joins->id;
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

            return [$batch, $left];
        });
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
