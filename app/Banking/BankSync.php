<?php

namespace App\Banking;

use App\Enums\ConnectionStatus;
use App\Finance\InvalidEntry;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use Carbon\CarbonImmutable;

/**
 * Brings the movements of a connection's linked accounts in through the statement
 * importer, so they get the same import keys (the provider's ids), dedupe and
 * categorisation rules as an uploaded file. Each sync re-reads a few days before the
 * last one to catch late postings; the unique import keys make that overlap harmless,
 * so running it twice, or a webhook arriving mid-sync, never duplicates anything.
 */
class BankSync
{
    /** How far back the first sync of a newly linked account reads. */
    public const INITIAL_DAYS = 90;

    public function __construct(
        private readonly BankingManager $banking,
        private readonly StatementImporter $importer,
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
                    $batch = $this->importer->import($connection->user, $account, $chunk, $this->batchName($connection, $link), 'api');
                    $written += $batch->imported_count;
                }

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
