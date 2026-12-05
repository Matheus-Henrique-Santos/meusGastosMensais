<?php

namespace App\Finance;

use App\Models\RecurringTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Turns recurrences into pending entries up to HORIZON_DAYS ahead, so upcoming bills
 * show in the month and in the balance forecast before they are paid.
 *
 * Each recurrence remembers the last date it covered (generated_through) and the next
 * run starts after it: an occurrence the person deleted is not brought back, and running
 * twice writes nothing new. The unique index on the entries covers concurrent runs.
 */
final class RecurringGenerator
{
    public const HORIZON_DAYS = 30;

    public function __construct(private readonly Ledger $ledger) {}

    /**
     * @return int how many entries were written, across every recurrence
     */
    public function run(CarbonImmutable $today): int
    {
        $written = 0;

        RecurringTransaction::query()
            ->whereDate('starts_on', '<=', $this->horizon($today)->toDateString())
            ->where(fn ($query) => $query->whereNull('generated_through')->orWhereNull('ends_on')->orWhereColumn('generated_through', '<', 'ends_on'))
            ->lazyById(200)
            ->each(function (RecurringTransaction $recurring) use ($today, &$written): void {
                $written += $this->generate($recurring, $today);
            });

        return $written;
    }

    public function generate(RecurringTransaction $recurring, CarbonImmutable $today): int
    {
        $account = $recurring->account()->first();

        // Archived accounts stop receiving entries; generation resumes if it is restored.
        if ($account === null || $account->isArchived()) {
            return 0;
        }

        $from = $recurring->generated_through !== null
            ? CarbonImmutable::parse($recurring->generated_through)->addDay()
            : $recurring->anchor();
        $to = $this->horizon($today);

        if ($recurring->ends_on !== null) {
            $to = $to->min(CarbonImmutable::parse($recurring->ends_on));
        }

        if ($to->lt($from)) {
            return 0;
        }

        return DB::transaction(function () use ($recurring, $account, $from, $to): int {
            $written = $this->ledger->recur($recurring, $account, $recurring->frequency->between($recurring->anchor(), $from, $to));

            $recurring->forceFill(['generated_through' => $to->toDateString()])->save();

            return $written;
        });
    }

    /**
     * After the recurrence changes: removes its pending entries from today on and writes
     * them again with the new values. Past entries and anything already paid stay as they are.
     */
    public function regenerate(RecurringTransaction $recurring, CarbonImmutable $today): int
    {
        return DB::transaction(function () use ($recurring, $today): int {
            $this->discardUpcoming($recurring, $today);

            $through = $recurring->generated_through !== null ? CarbonImmutable::parse($recurring->generated_through) : null;

            if ($through !== null && $through->gte($today)) {
                $recurring->forceFill(['generated_through' => $today->subDay()->max($recurring->anchor()->subDay())->toDateString()])->save();
            }

            return $this->generate($recurring, $today);
        });
    }

    /** Pending entries of the recurrence dated today or later. */
    public function discardUpcoming(RecurringTransaction $recurring, CarbonImmutable $today): int
    {
        return $recurring->transactions()
            ->where('paid', false)
            ->whereDate('occurred_on', '>=', $today->toDateString())
            ->delete();
    }

    private function horizon(CarbonImmutable $today): CarbonImmutable
    {
        return $today->addDays(self::HORIZON_DAYS);
    }
}
