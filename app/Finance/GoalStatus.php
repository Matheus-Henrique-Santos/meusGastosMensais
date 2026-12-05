<?php

namespace App\Finance;

use App\Models\SavingsGoal;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Where a goal stands today. The monthly suggestion spreads what is missing over the
 * months left, this one included, rounded up to the cent so following it always
 * reaches the target.
 */
final readonly class GoalStatus
{
    public function __construct(
        public SavingsGoal $goal,
        public Money $saved,
        public CarbonImmutable $today,
    ) {}

    public function missing(): Money
    {
        return Money::fromCents(max(0, $this->goal->target->cents - $this->saved->cents));
    }

    public function achieved(): bool
    {
        return $this->saved->cents >= $this->goal->target->cents;
    }

    /** From 0 to 1. */
    public function share(): float
    {
        return $this->goal->target->cents <= 0 ? 1.0 : min(1.0, max(0, $this->saved->cents) / $this->goal->target->cents);
    }

    public function overdue(): bool
    {
        return ! $this->achieved() && $this->goal->due_on !== null && $this->goal->due_on->toDateString() < $this->today->toDateString();
    }

    public function monthsLeft(): ?int
    {
        if ($this->goal->due_on === null || $this->overdue()) {
            return null;
        }

        $due = CarbonImmutable::parse($this->goal->due_on)->startOfMonth();

        return max(1, (int) $this->today->startOfMonth()->diffInMonths($due) + 1);
    }

    public function monthly(): ?Money
    {
        $months = $this->monthsLeft();

        if ($months === null || $this->achieved()) {
            return null;
        }

        $missing = $this->missing()->cents;

        return Money::fromCents(intdiv($missing + $months - 1, $months));
    }
}
