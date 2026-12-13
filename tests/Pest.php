<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

/*
| motor-credito v1 bodies (/v3/api-docs: SimulationResponse and Problem), shared by
| the adapter and screen tests.
*/

/** Shaped like the README example (R$ 10.000,00 in 12x at 1%, IOF financed); interest floored, not the service's exact cents. */
function motorSimulation(): array
{
    $installments = [];
    $balance = 1_020_576;

    foreach (range(1, 12) as $n) {
        $interest = intdiv($balance, 100);
        $amortization = $n === 12 ? $balance : 90677 - $interest;
        $balance -= $amortization;
        $installments[] = [
            'n' => $n,
            'due_date' => CarbonImmutable::parse('2027-01-31')->addMonthsNoOverflow($n - 1)->toDateString(),
            'payment_cents' => $interest + $amortization,
            'interest_cents' => $interest,
            'amortization_cents' => $amortization,
            'balance_cents' => $balance,
        ];
    }

    return [
        'method' => 'PRICE', 'principal_cents' => 1_000_000, 'term_months' => 12, 'monthly_rate' => '0.01',
        'first_due_date' => '2027-01-31', 'contract_date' => '2027-01-01', 'borrower_type' => 'PF', 'iof_financed' => true, 'fees_cents' => 0,
        'product' => null, 'score' => null, 'rate_table_version' => null,
        'iof_cents' => 20576, 'financed_cents' => 1_020_576, 'released_cents' => 1_000_000,
        'cet_monthly' => '0.013180', 'cet_yearly' => '0.172697',
        'installments' => $installments,
        'totals' => ['payment_cents' => array_sum(array_column($installments, 'payment_cents')), 'interest_cents' => array_sum(array_column($installments, 'interest_cents')), 'amortization_cents' => 1_020_576],
    ];
}

function motorProblem(int $status, string $code, array $errors = []): array
{
    return array_filter(['type' => 'about:blank', 'title' => 'Erro', 'status' => $status, 'code' => $code, 'detail' => 'detalhe', 'errors' => $errors ?: null], fn ($value) => $value !== null);
}
