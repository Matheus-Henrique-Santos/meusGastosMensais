<?php

namespace App\Credit;

use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The schedule computed here, with the same rules as motor-credito, so both drivers
 * give the same installments (checked cent by cent against the real service in the
 * `credito-live` group):
 *
 * - exact decimal arithmetic (bcmath, 40 places) and every interest, payment and
 *   amortization rounded to the cent half-to-even (banker's rounding);
 * - Price re-amortized every month: the payment is recalculated on the remaining balance
 *   and term, so rounding never piles up into a "balloon" last installment;
 * - SAC: fixed amortization P / n, rounding residue in the last installment;
 * - the last installment always clears the balance;
 * - due dates counted from the first one (31/01 → 28/02 → 31/03);
 * - contract today: when the first due date is more than 30 days away, the extra days'
 *   interest goes into the first installment, balance × ((1 + i)^(days / 30) − 1).
 *
 * No IOF and no CET: those come only from motor-credito.
 *
 * The powers (1 + i)^k are built once by repeated multiplication instead of a bcpow per
 * month: re-amortizing 420 months used to take ~130 ms, now well under 10 ms.
 */
final class LocalLoanSimulator implements LoanSimulator
{
    private const SCALE = 40;

    private const REGULAR_PERIOD_DAYS = 30;

    public function simulate(LoanRequest $request, ?CarbonImmutable $today = null): LoanSimulation
    {
        $contract = ($today ?? CarbonImmutable::today())->startOfDay();
        $rate = $request->monthlyRate;
        $n = $request->termMonths;
        $principal = $request->principal->cents;
        $price = $request->method === LoanMethod::Price;
        $reamortize = $price && bccomp($rate, '0', self::SCALE) > 0;

        $powers = $price ? self::powers($rate, $n) : [];
        $fixed = $price ? self::round(self::pricePayment($principal, $n, $rate, $powers)) : self::sacAmortization($principal, $n);
        $firstFactor = self::firstPeriodFactor($rate, $contract, $request->firstDueDate);

        $balance = $principal;
        $installments = [];

        for ($number = 1; $number <= $n; $number++) {
            $regular = self::round(bcmul((string) $balance, $rate, self::SCALE));
            $interest = $number === 1 ? self::round(bcmul((string) $balance, $firstFactor, self::SCALE)) : $regular;

            $amortization = match (true) {
                $number === $n => $balance,
                // Payment recalculated on what is left, minus this month's regular interest;
                // the extra interest of a longer first period never reduces the amortization.
                $reamortize => self::clamp(self::round(self::pricePayment($balance, $n - $number + 1, $rate, $powers)) - $regular, $balance),
                $price => self::clamp($fixed - $regular, $balance),
                default => min($fixed, $balance),
            };

            $balance -= $amortization;

            $installments[] = new LoanInstallment(
                $number,
                $request->firstDueDate->addMonthsNoOverflow($number - 1),
                Money::fromCents($interest + $amortization),
                Money::fromCents($interest),
                Money::fromCents($amortization),
                Money::fromCents($balance),
            );
        }

        return new LoanSimulation($installments, $request->principal);
    }

    /**
     * Exact PMT = P · i · (1+i)^n / ((1+i)^n − 1); P / n without interest.
     *
     * @param  array<int, string>  $powers  (1 + i)^k for k = 0..n, from powers()
     */
    private static function pricePayment(int $principal, int $n, string $rate, array $powers): string
    {
        if (bccomp($rate, '0', self::SCALE) === 0) {
            return bcdiv((string) $principal, (string) $n, self::SCALE);
        }

        $factor = $powers[$n];

        return bcdiv(bcmul(bcmul((string) $principal, $rate, self::SCALE), $factor, self::SCALE), bcsub($factor, '1', self::SCALE), self::SCALE);
    }

    /**
     * (1 + i)^k for k = 0..n, one multiplication each (n ≤ 420).
     *
     * @return array<int, string>
     */
    private static function powers(string $rate, int $n): array
    {
        $base = bcadd('1', $rate, self::SCALE);
        $powers = ['1'];

        for ($k = 1; $k <= $n; $k++) {
            $powers[$k] = bcmul($powers[$k - 1], $base, self::SCALE);
        }

        return $powers;
    }

    /**
     * P / n rounded; the floor when rounding up would make the first n − 1 installments
     * amortize more than the principal (tiny amounts for the term).
     */
    private static function sacAmortization(int $principal, int $n): int
    {
        $rounded = self::round(bcdiv((string) $principal, (string) $n, self::SCALE));

        return $rounded * ($n - 1) > $principal ? intdiv($principal, $n) : $rounded;
    }

    /** i for a first period of up to 30 days; (1+i)^(days / 30) − 1 for a longer one. */
    private static function firstPeriodFactor(string $rate, CarbonImmutable $contract, CarbonImmutable $firstDue): string
    {
        $days = (int) $contract->diffInDays($firstDue->startOfDay(), false);

        if ($days <= self::REGULAR_PERIOD_DAYS || bccomp($rate, '0', self::SCALE) === 0) {
            return $rate;
        }

        // Same floating point step as the service (only to get the factor; money stays exact).
        return sprintf('%.30F', expm1($days / self::REGULAR_PERIOD_DAYS * log1p((float) $rate)));
    }

    /** Half-to-even rounding of a non-negative decimal string to an integer. */
    private static function round(string $value): int
    {
        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        $whole = (int) $integer;

        return match (true) {
            $fraction === '' => $whole,
            $fraction === '5' => $whole % 2 === 0 ? $whole : $whole + 1,
            default => $fraction[0] >= '5' ? $whole + 1 : $whole,
        };
    }

    private static function clamp(int $value, int $max): int
    {
        return max(0, min($value, $max));
    }
}
