<?php

namespace App\Finance;

use Carbon\CarbonImmutable;

/**
 * When a credit card closes and is due. A purchase made before the closing day goes
 * on the invoice that closes that month; one made on the closing day or after goes on
 * the next. Invoices are identified by the month they close in. A due day after the
 * closing day falls in the same month, otherwise in the following one.
 */
final readonly class BillingCycle
{
    public function __construct(public int $closingDay, public int $dueDay) {}

    /**
     * The invoice (first day of the month it closes in) a purchase on this date goes to.
     */
    public function invoiceMonthFor(CarbonImmutable $date): CarbonImmutable
    {
        $month = $date->startOfMonth();

        return $date->startOfDay()->lt($this->closingOn($month)) ? $month : $month->addMonthNoOverflow();
    }

    public function closingOn(CarbonImmutable $month): CarbonImmutable
    {
        return self::day($month->startOfMonth(), $this->closingDay);
    }

    public function dueOn(CarbonImmutable $month): CarbonImmutable
    {
        $month = $month->startOfMonth();

        return self::day($this->dueDay > $this->closingDay ? $month : $month->addMonthNoOverflow(), $this->dueDay);
    }

    private static function day(CarbonImmutable $month, int $day): CarbonImmutable
    {
        return $month->setDay(min($day, $month->daysInMonth));
    }
}
