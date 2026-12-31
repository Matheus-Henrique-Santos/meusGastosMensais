<?php

namespace App\Banking;

use App\Enums\AccountType;
use App\Enums\ConnectionStatus;
use App\Enums\TransactionType;
use App\Finance\InvalidEntry;
use App\Finance\Ledger;
use App\Import\CardPayments;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\ImportBatch;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Brings the movements of a connection's linked accounts in through the statement
 * importer, so they get the same import keys (the provider's ids), dedupe and
 * categorisation rules as an uploaded file. Each sync re-reads a few days before the
 * last one to catch late postings; the unique import keys make that overlap harmless,
 * so running it twice, or a webhook arriving mid-sync, never duplicates anything.
 *
 * Nobody looks at a preview here: a payment of a card invoice that seems to be the same money
 * as an entry already in the other account (the expense of the bank account, or the payment
 * the card got) waits for the person (PendingCardJoin) instead of joining it.
 */
class BankSync
{
    /** How far back the first sync of a newly linked account reads. */
    public const INITIAL_DAYS = 90;

    public function __construct(
        private readonly BankingManager $banking,
        private readonly StatementImporter $importer,
        private readonly Ledger $ledger,
    ) {}

    /**
     * Returns how many new transactions were written.
     */
    public function sync(BankConnection $connection): int
    {
        if (! $connection->status->syncs()) {
            return 0;
        }

        $connection->loadMissing('user');
        $driver = $this->banking->driver($connection->provider);
        $today = CarbonImmutable::today();
        $overlap = (int) config('banking.sync_overlap_days', 7);
        $written = 0;

        $links = $connection->links()->whereNotNull('account_id')->with('account')->orderBy('id')->get();

        $current = '';

        try {
            foreach ($links as $link) {
                $current = $link->name;
                $account = $link->account;

                if ($account === null || $account->isArchived() || $account->user_id !== $connection->user_id) {
                    continue;
                }

                $since = $link->synced_through === null
                    ? $today->subDays(self::INITIAL_DAYS)
                    : CarbonImmutable::parse($link->synced_through)->subDays($overlap);

                $lines = $this->namespaced($connection->provider, $driver->transactions($connection, $link->external_account_id, $since));

                foreach (array_chunk($lines, StatementImporter::MAX_LINES) as $chunk) {
                    $written += $this->importWhileLinked($connection, $link, $account, $chunk);
                }

                $this->offerFreedExpenses($connection, $link, $account);

                // Linked to another account meanwhile, that one still has to read everything.
                BankAccountLink::query()->whereKey($link->id)->where('account_id', $account->id)->update(['synced_through' => $today->toDateString()]);
            }
        } catch (ProviderUnavailable $e) {
            return $this->fail($connection, $e->getMessage(), $written);
        } catch (InvalidEntry $e) {
            // A movement the ledger refuses (over the per-entry cap, say) would fail the job
            // on every retry; the account's batch was rolled back, so flag it for a person.
            return $this->fail($connection, 'Uma movimentação de "'.$current.'" foi recusada: '.$e->getMessage(), $written);
        }

        $connection->forceFill([
            'status' => ConnectionStatus::Active,
            'last_error' => null,
            'last_synced_at' => now(),
        ])->save();

        return $written;
    }

    /**
     * The person may link the bank account to another one, and move its entries there, while
     * the provider answers: written to the old account now, they would be on both.
     *
     * @param  list<StatementLine>  $lines
     */
    private function importWhileLinked(BankConnection $connection, BankAccountLink $link, Account $account, array $lines): int
    {
        return DB::transaction(function () use ($connection, $link, $account, $lines): int {
            $this->ledger->lockImports($account->user_id);

            if (! BankAccountLink::query()->whereKey($link->id)->where('account_id', $account->id)->exists()) {
                return 0;
            }

            [$batch, $pairs] = $this->importer->importForReview($connection->user, $account, $lines, $this->batchName($connection, $link), 'api');
            $this->awaitConfirmation($connection, $pairs);

            return $batch->imported_count;
        });
    }

    /**
     * A payment of this card that a sync brought while the expense it seems to be waited with
     * another payment (see PendingCardJoin::taken) gets that expense once the person left the
     * other pair apart: only an expense whose pair was open when the payment came in, so that one
     * the person declined on a statement file is not asked again. Joined instead, the expense is
     * gone and nothing changes here; a pair that went away otherwise (its payment deleted, or
     * joined by hand with another expense) frees nothing, and the expense waits for the person.
     */
    private function offerFreedExpenses(BankConnection $connection, BankAccountLink $link, Account $account): void
    {
        if (! $account->isCreditCard()) {
            return;
        }

        DB::transaction(function () use ($connection, $link, $account): void {
            $this->ledger->lockImports($account->user_id);

            if (! BankAccountLink::query()->whereKey($link->id)->where('account_id', $account->id)->exists()) {
                return;
            }

            $connections = BankConnection::query()->select('id')->where('user_id', $account->user_id);
            $since = CarbonImmutable::today()->subDays(self::INITIAL_DAYS);
            $dismissed = PendingCardJoin::query()
                ->whereNotNull('dismissed_at')
                ->whereIn('bank_connection_id', $connections)
                ->whereHas('expense', fn ($query) => $query
                    ->whereNull('transfer_id')
                    ->where('type', TransactionType::Expense)
                    ->where('occurred_on', '>=', $since->subDays(CardPayments::DAYS)->toDateString()))
                ->get(['credit_id', 'expense_id', 'created_at', 'dismissed_at']);

            if ($dismissed->isEmpty()) {
                return;
            }

            $waiting = Transaction::query()
                ->where('account_id', $account->id)
                ->where('type', TransactionType::Income)
                ->where('invoice_payment', true)
                ->whereNull('transfer_id')
                ->where('occurred_on', '>=', $since->toDateString())
                ->whereHas('importBatch', fn ($query) => $query->where('format', 'api'))
                ->whereNotIn('id', PendingCardJoin::query()->open()->whereIn('bank_connection_id', $connections)->select('credit_id'))
                ->orderBy('occurred_on')
                ->orderBy('id')
                ->get();

            $taken = PendingCardJoin::taken($account->user_id, 'expense_id');
            $now = now();

            foreach ($waiting as $credit) {
                $own = $dismissed->where('credit_id', $credit->id)->pluck('expense_id')->map(intval(...))->all();
                // Only an expense this payment came in too late for: another pair was waiting with it.
                $freed = array_values(array_diff(
                    $dismissed
                        ->filter(fn (PendingCardJoin $pair): bool => $pair->credit_id !== $credit->id
                            && $pair->dismissed_at !== null
                            && $credit->created_at->gte($pair->created_at)
                            && $credit->created_at->lte($pair->dismissed_at))
                        ->pluck('expense_id')
                        ->map(intval(...))
                        ->unique()
                        ->all(),
                    $own,
                    $taken,
                ));

                if ($freed === []) {
                    continue;
                }

                $credit->setRelation('account', $account);
                $expense = $this->ledger->anotherExpenseFor($credit, [], $freed);

                if ($expense === null) {
                    continue;
                }

                PendingCardJoin::query()->insertOrIgnore([
                    'bank_connection_id' => $connection->id,
                    'credit_id' => $credit->id,
                    'expense_id' => $expense->id,
                    'created_at' => $now,
                ]);
                $taken[] = $expense->id;
            }
        });
    }

    /**
     * A payment that came to a card and the expense of a bank account it seems to be stay
     * apart until the person says they are the same money (see BankConnections), whichever of
     * the two came first: a power bill paid by direct debit on the same day may look just like it.
     *
     * @param  list<array{credit: int, expense: int}>  $pairs
     */
    private function awaitConfirmation(BankConnection $connection, array $pairs): void
    {
        $now = now();

        PendingCardJoin::query()->insertOrIgnore(array_map(fn (array $pair): array => [
            'bank_connection_id' => $connection->id,
            'credit_id' => $pair['credit'],
            'expense_id' => $pair['expense'],
            'created_at' => $now,
        ], $pairs));
    }

    /**
     * Pairs brought by these connections still waiting for the person, oldest first (one payment
     * may wait with more than one expense).
     *
     * @param  array<int, int|string>  $connections
     * @return Collection<int, PendingCardJoin>
     */
    public function awaitingConfirmation(array $connections): Collection
    {
        return PendingCardJoin::query()
            ->whereIn('bank_connection_id', $connections)
            ->open()
            ->with(['credit.account', 'expense.account', 'expense.category'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Where the movements of a linked bank account went before, when it fed another account
     * (through this connection or one closed since) and some could still move to the one it
     * feeds now. An account that receives a bank account of the same name, from the same bank,
     * is not it: two people of a family may use that bank.
     *
     * @return array{account: Account, batches: list<int>, count: int}|null
     */
    public function broughtElsewhere(BankAccountLink $link): ?array
    {
        $account = $link->account;

        if ($account === null || $account->isCreditCard()) {
            return null;
        }

        $batches = ImportBatch::query()
            ->where('user_id', $link->connection->user_id)
            ->where('format', 'api')
            ->where('filename', mb_substr($this->batchName($link->connection, $link), 0, 255))
            ->where('account_id', '!=', $account->id)
            ->whereNotIn('account_id', BankAccountLink::query()
                ->select('account_id')
                ->whereNotNull('account_id')
                ->where('name', $link->name)
                ->whereHas('connection', fn ($query) => $query->where('provider', $link->connection->provider))
                ->whereKeyNot($link->id))
            ->whereHas('account', fn ($query) => $query->where('type', '!=', AccountType::CreditCard))
            ->with('account')
            ->latest('id')
            ->get();

        foreach ($batches->groupBy('account_id') as $group) {
            $from = $group->firstOrFail()->account;
            $ids = array_values($group->map(fn (ImportBatch $batch): int => $batch->id)->all());
            $count = $this->ledger->countMovable($from, $account, $ids);

            if ($count > 0) {
                return ['account' => $from, 'batches' => $ids, 'count' => $count];
            }
        }

        return null;
    }

    private function fail(BankConnection $connection, string $error, int $written): int
    {
        $connection->forceFill([
            'status' => ConnectionStatus::Failing,
            'last_error' => mb_substr($error, 0, 255),
        ])->save();

        return $written;
    }

    /**
     * Prefixes the provider's ids with the provider, so they can never collide with the
     * FITIDs of a statement file imported into the same account.
     *
     * @param  list<StatementLine>  $lines
     * @return list<StatementLine>
     */
    private function namespaced(string $provider, array $lines): array
    {
        return array_map(fn (StatementLine $line): StatementLine => new StatementLine(
            $line->date,
            $line->amount,
            $line->description,
            $line->externalId === null || $line->externalId === '' ? null : $provider.':'.$line->externalId,
        ), $lines);
    }

    private function batchName(BankConnection $connection, BankAccountLink $link): string
    {
        return $this->banking->label($connection->provider).' · '.$link->name;
    }
}
