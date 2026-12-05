<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * How often a recurring entry repeats, anchored on its first date. Every occurrence is
 * computed from the anchor (not from the previous one), so a bill on the 31st falls on
 * the last day of short months and goes back to the 31st right after.
 */
enum Frequency: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'Semanal',
            self::Monthly => 'Mensal',
            self::Yearly => 'Anual',
        };
    }

    /** The n-th occurrence (0 is the anchor itself). */
    public function occurrence(CarbonImmutable $anchor, int $n): CarbonImmutable
    {
        return match ($this) {
            self::Weekly => $anchor->addWeeks($n),
            self::Monthly => $anchor->addMonthsNoOverflow($n),
            self::Yearly => $anchor->addYearsNoOverflow($n),
        };
    }

    /**
     * Occurrences inside [from, to], both inclusive.
     *
     * @return list<CarbonImmutable>
     */
    public function between(CarbonImmutable $anchor, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [];

        for ($n = $this->firstIndexFrom($anchor, $from); ($date = $this->occurrence($anchor, $n))->lte($to); $n++) {
            if ($date->gte($from)) {
                $dates[] = $date;
            }
        }

        return $dates;
    }

    /** "Todo dia 10", "Toda segunda-feira", "Todo ano em 05/03". */
    public function describe(CarbonImmutable $anchor): string
    {
        return match ($this) {
            self::Weekly => ($anchor->isWeekend() ? 'Todo ' : 'Toda ').$anchor->locale('pt_BR')->translatedFormat('l'),
            self::Monthly => $anchor->day >= 29 ? "Todo dia {$anchor->day} (ou o último dia do mês)" : "Todo dia {$anchor->day}",
            self::Yearly => 'Todo ano em '.$anchor->format('d/m'),
        };
    }

    /** Skips whole periods before `from` instead of walking from the anchor one by one. */
    private function firstIndexFrom(CarbonImmutable $anchor, CarbonImmutable $from): int
    {
        if ($from->lte($anchor)) {
            return 0;
        }

        $elapsed = match ($this) {
            self::Weekly => intdiv((int) $anchor->diffInDays($from), 7),
            self::Monthly => (int) $anchor->diffInMonths($from),
            self::Yearly => (int) $anchor->diffInYears($from),
        };

        return max(0, $elapsed - 1);
    }
}
