<?php

namespace App\Console\Commands;

use App\Finance\RecurringGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class GenerateRecurringTransactions extends Command
{
    protected $signature = 'recurring:generate';

    protected $description = 'Writes the pending entries of every recurrence for the next 30 days';

    public function handle(RecurringGenerator $generator): int
    {
        $written = $generator->run(CarbonImmutable::today());

        $this->components->info("{$written} lançamento(s) recorrente(s) gerado(s).");

        return self::SUCCESS;
    }
}
