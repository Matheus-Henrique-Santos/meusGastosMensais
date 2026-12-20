<?php

namespace App\Import;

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

        foreach ($lines as $index => $line) {
            $key = $keys[$index];
            $duplicate = isset($existing[$key]) || isset($dismissed[$key]) || isset($seen[$key]) || $line->amount->isZero();
            $recorded = $duplicate ? null : $payments->recorded($line);
            $payment = $duplicate || $recorded !== null ? null : $payments->cardPaid($line);
            $duplicate = $duplicate || $recorded !== null;
            $category = $duplicate || $payment !== null ? null : $categorizer->categoryFor($line->description, $line->amount, $account->id);

            $rows[] = new PreviewRow($line, $key, $duplicate, $category, isset($dismissed[$key]), $recorded, $payment);
            $seen[$key] = true;
        }

        return $rows;
    }

    /**
     * @param  list<StatementLine>  $lines
     */
    public function import(User $user, Account $account, array $lines, string $filename, string $format): ImportBatch
    {
        return DB::transaction(function () use ($user, $account, $lines, $filename, $format): ImportBatch {
            // One import at a time per person: the bank account and the card may come in at once,
            // and each has to see the payment the other wrote.
            User::query()->whereKey($account->user_id)->lock('for no key update')->value('id');

            $rows = $this->preview($account, $lines);
            $batch = new ImportBatch([
                'filename' => mb_substr($filename, 0, 255),
                'format' => $format,
                'lines_count' => count($rows),
            ]);
            $batch->user()->associate($user);
            $batch->account()->associate($account);
            $batch->save();

            [$new, $categories, $paid] = [[], [], []];

            foreach ($rows as $row) {
                if (! $row->duplicate) {
                    $new[$row->key] = $row->line;
                    $categories[$row->key] = $row->categoryId;
                    $paid[$row->key] = $row->payment;
                } elseif ($row->recordedId !== null) {
                    $this->ledger->confirmPayment($account, $row->recordedId, $batch, $row->key);
                }
            }

            // The unique index has the last word: a concurrent import of the same file
            // makes some inserts no-ops, and the counts below reflect that.
            $imported = $this->ledger->import($user, $account, $batch, $new, array_filter($categories), array_filter($paid));

            $batch->forceFill(['imported_count' => $imported, 'skipped_count' => count($rows) - $imported])->save();

            return $batch;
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
