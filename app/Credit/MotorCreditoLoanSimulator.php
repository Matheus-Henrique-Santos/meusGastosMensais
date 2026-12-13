<?php

namespace App\Credit;

use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Asks motor-credito for the schedule, with IOF and CET.
 *
 * Contract used (motor-credito v1, bearer API key "mc_…"):
 * - POST /v1/simulations {principal_cents, term_months, method PRICE|SAC, monthly_rate
 *   (decimal fraction as text), first_due_date, iof_financed} → 200
 *   {iof_cents, financed_cents, released_cents, cet_monthly, cet_yearly,
 *    installments[{n, due_date, payment_cents, interest_cents, amortization_cents, balance_cents}]}
 *   The contract date is the service's today (Brasília), like the local calculation.
 * - 422 application/problem+json {code: invalid_input, errors[{field, code, message}]}:
 *   the input is refused and the messages go next to the form fields (no fallback:
 *   the local calculation would just hide the problem).
 * - anything else (down, slow, 401/403, 5xx, unexpected body) → CreditUnavailable,
 *   or the local calculation when CREDIT_FALLBACK=true (default).
 */
final class MotorCreditoLoanSimulator implements LoanSimulator
{
    /** Service field → form field. */
    private const FIELDS = [
        'principal_cents' => 'principal',
        'term_months' => 'term',
        'monthly_rate' => 'rate',
        'method' => 'method',
        'first_due_date' => 'firstDueDate',
        'contract_date' => 'firstDueDate',
        'iof_financed' => 'principal',
    ];

    /** Messages for the codes a person can cause from this form; others keep the service's. */
    private const MESSAGES = [
        'principal_cents.out_of_range' => 'Informe um valor entre R$ 0,01 e R$ 999.999.999,99.',
        'principal_cents.too_small_for_term' => 'O valor precisa dar pelo menos 1 centavo por parcela.',
        'principal_cents.financed_out_of_range' => 'Com o IOF, o valor financiado passa do limite do serviço de crédito.',
        'iof_financed.iof_not_converged' => 'Não foi possível calcular o IOF desse valor; tente outro valor ou prazo.',
        'term_months.out_of_range' => 'O prazo vai de 1 a 420 meses.',
        'monthly_rate.out_of_range' => 'A taxa vai de 0% a 20% ao mês.',
        'monthly_rate.invalid_decimal' => 'A taxa vai de 0% a 20% ao mês.',
        'first_due_date.in_the_past' => 'O 1º vencimento não pode ser antes de hoje.',
        'first_due_date.too_far' => 'O 1º vencimento pode ser no máximo daqui a um ano.',
        'contract_date.cet_out_of_range' => 'Vencimento muito próximo para esse prazo: o custo efetivo fica fora da escala. Escolha outra data.',
    ];

    public function __construct(private readonly LocalLoanSimulator $local) {}

    public function simulate(LoanRequest $request): LoanSimulation
    {
        try {
            return $this->remote($request);
        } catch (CreditUnavailable $exception) {
            $fallback = (bool) config('credit.motor_credito.fallback', true);

            // A missing or refused key, or a request the service no longer accepts, will not fix itself.
            $misconfigured = preg_match('/^(HTTP (400|401|403|404|405|415)\b|sem MOTOR_CREDITO_API_KEY)/', $exception->getMessage()) === 1;
            Log::log($misconfigured ? 'error' : 'warning', $fallback ? 'motor-credito indisponível; simulação calculada localmente.' : 'motor-credito indisponível.', ['reason' => $exception->getMessage()]);

            if (! $fallback) {
                throw $exception;
            }

            $local = $this->local->simulate($request);

            return new LoanSimulation($local->installments, $local->financed, fellBack: true);
        }
    }

    private function remote(LoanRequest $request): LoanSimulation
    {
        $key = config('credit.motor_credito.key');

        if (! is_string($key) || $key === '') {
            throw new CreditUnavailable('sem MOTOR_CREDITO_API_KEY');
        }

        $timeout = max(1, (int) config('credit.motor_credito.timeout', 5));

        try {
            $response = Http::baseUrl((string) config('credit.motor_credito.url'))
                ->withToken($key)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(min(3, $timeout))
                ->timeout($timeout)
                ->post('/v1/simulations', [
                    'principal_cents' => $request->principal->cents,
                    'term_months' => $request->termMonths,
                    'method' => $request->method->value,
                    'monthly_rate' => $request->monthlyRate,
                    'first_due_date' => $request->firstDueDate->toDateString(),
                    'iof_financed' => $request->financeIof,
                ]);
        } catch (ConnectionException $exception) {
            throw new CreditUnavailable('fora do ar', previous: $exception);
        }

        if ($response->status() === 422) {
            throw $this->invalid($response);
        }

        if (! $response->successful()) {
            $code = $response->json('code');

            throw new CreditUnavailable('HTTP '.$response->status().(is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/', $code) === 1 ? ' '.$code : ''));
        }

        return $this->simulation($response->json(), $request);
    }

    private function invalid(Response $response): InvalidLoan|CreditUnavailable
    {
        $errors = [];

        foreach ((array) $response->json('errors') as $error) {
            $field = is_array($error) ? $error['field'] ?? null : null;
            $code = is_array($error) ? $error['code'] ?? null : null;

            if (! is_string($field) || ! is_string($code)) {
                continue;
            }

            $message = $error['message'] ?? null;
            $errors[self::FIELDS[$field] ?? 'principal'] ??= self::MESSAGES[$field.'.'.$code]
                ?? (is_string($message) && $message !== '' ? 'Recusado pelo serviço de crédito: '.mb_strimwidth($message, 0, 200, '…') : 'Valor recusado pelo serviço de crédito.');
        }

        // A 422 without per-field errors is not one this form can fix.
        return $errors === [] ? new CreditUnavailable('HTTP 422 sem erros por campo') : new InvalidLoan($errors);
    }

    private function simulation(mixed $body, LoanRequest $request): LoanSimulation
    {
        if (! is_array($body) || ! is_array($body['installments'] ?? null) || $body['installments'] === []) {
            throw new CreditUnavailable('simulação sem parcelas');
        }

        $installments = [];

        foreach (array_values($body['installments']) as $index => $row) {
            $installments[] = $this->installment($row, $index + 1);
        }

        $financed = self::money($body, 'financed_cents');
        $amortized = array_sum(array_map(fn (LoanInstallment $i) => $i->amortization->cents, $installments));

        // A schedule that does not add up is not one to show.
        if (count($installments) !== $request->termMonths || $amortized !== $financed->cents || $installments[count($installments) - 1]->balance->cents !== 0) {
            throw new CreditUnavailable('cronograma inconsistente');
        }

        return new LoanSimulation(
            $installments,
            $financed,
            iof: self::money($body, 'iof_cents'),
            released: self::money($body, 'released_cents'),
            cetMonthly: self::rate($body, 'cet_monthly'),
            cetYearly: self::rate($body, 'cet_yearly'),
            fromService: true,
        );
    }

    private function installment(mixed $row, int $expected): LoanInstallment
    {
        $due = is_array($row) && is_string($row['due_date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['due_date']) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $row['due_date'])
            : null;

        if (! is_array($row) || ($row['n'] ?? null) !== $expected || ! $due instanceof CarbonImmutable) {
            throw new CreditUnavailable('parcela em formato inesperado');
        }

        return new LoanInstallment(
            $expected,
            $due,
            self::money($row, 'payment_cents'),
            self::money($row, 'interest_cents'),
            self::money($row, 'amortization_cents'),
            self::money($row, 'balance_cents'),
        );
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function money(array $data, string $key): Money
    {
        $cents = $data[$key] ?? null;

        if (! is_int($cents) || $cents < 0 || $cents > Money::MAX_CENTS) {
            throw new CreditUnavailable("{$key} inesperado");
        }

        return Money::fromCents($cents);
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function rate(array $data, string $key): string
    {
        $rate = $data[$key] ?? null;

        if (! is_string($rate) || preg_match('/^\d{1,16}\.\d{1,10}$/', $rate) !== 1) {
            throw new CreditUnavailable("{$key} inesperado");
        }

        return $rate;
    }
}
