<?php

namespace App\Listeners;

use App\Events\ExpensesRecorded;
use App\Finance\BudgetMonitor;
use App\Models\User;
use Carbon\CarbonImmutable;

class CheckBudgets
{
    public function __construct(private readonly BudgetMonitor $monitor) {}

    public function handle(ExpensesRecorded $event): void
    {
        $user = User::query()->find($event->userId);

        if ($user === null) {
            return;
        }

        foreach ($event->months as $month) {
            $this->monitor->check($user, CarbonImmutable::parse($month));
        }
    }
}
