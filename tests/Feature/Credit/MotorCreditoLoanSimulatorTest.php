<?php

use App\Credit\CreditUnavailable;
use App\Credit\InvalidLoan;
use App\Credit\LoanMethod;
use App\Credit\LoanRequest;
use App\Credit\LoanSimulator;
use App\Credit\LocalLoanSimulator;
use App\Credit\MotorCreditoLoanSimulator;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Bodies follow motor-credito v1 (/v3/api-docs): SimulationResponse and Problem.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00'));

    config([
        'credit.driver' => 'motor-credito',
        'credit.motor_credito.url' => 'http://motor-credito.test',
        'credit.motor_credito.key' => 'mc_dev_matheus_123',
        'credit.motor_credito.fallback' => true,
    ]);
});

function motorLoanRequest(): LoanRequest
{
    return new LoanRequest(Money::fromCents(1_000_000), 12, '0.01', LoanMethod::Price, CarbonImmutable::parse('2027-01-31'));
}

it('is the simulator when CREDIT_DRIVER=motor-credito, and local otherwise', function () {
    expect(app(LoanSimulator::class))->toBeInstanceOf(MotorCreditoLoanSimulator::class);

    config(['credit.driver' => 'local']);

    expect(app(LoanSimulator::class))->toBeInstanceOf(LocalLoanSimulator::class);
});

it('sends the loan in the service contract and reads the schedule with IOF and CET', function () {
    Http::fake(['motor-credito.test/v1/simulations' => Http::response(motorSimulation(), 200)]);

    $simulation = app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest());

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'http://motor-credito.test/v1/simulations'
        && $request->hasHeader('Authorization', 'Bearer mc_dev_matheus_123')
        && $request->isJson()
        && $request->data() === [
            'principal_cents' => 1_000_000,
            'term_months' => 12,
            'method' => 'PRICE',
            'monthly_rate' => '0.01',
            'first_due_date' => '2027-01-31',
            'iof_financed' => true,
        ]);

    expect($simulation->fromService)->toBeTrue()
        ->and($simulation->fellBack)->toBeFalse()
        ->and($simulation->installments)->toHaveCount(12)
        ->and($simulation->installments[0]->payment->cents)->toBe(90677)
        ->and($simulation->installments[1]->dueDate->toDateString())->toBe('2027-02-28')
        ->and($simulation->installments[11]->balance->cents)->toBe(0)
        ->and([$simulation->iof?->cents, $simulation->financed->cents, $simulation->released?->cents])->toBe([20576, 1_020_576, 1_000_000])
        ->and([$simulation->cetMonthly, $simulation->cetYearly])->toBe(['0.013180', '0.172697']);
});

it('puts the service refusals next to the form fields, without falling back', function () {
    Http::fake(['motor-credito.test/*' => Http::response(motorProblem(422, 'invalid_input', [
        ['field' => 'principal_cents', 'code' => 'too_small_for_term', 'message' => 'deve ser de pelo menos 1 centavo por parcela (12 centavos para 12x)'],
        ['field' => 'first_due_date', 'code' => 'too_far', 'message' => 'deve ser no máximo um ano a partir de hoje'],
        ['field' => 'borrower_type', 'code' => 'invalid_borrower_type', 'message' => 'deve ser PF ou PJ'],
    ]), 422, ['Content-Type' => 'application/problem+json'])]);

    try {
        app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest());
        $this->fail('a recusa do serviço foi engolida');
    } catch (InvalidLoan $invalid) {
        expect($invalid->errors)->toBe([
            'principal' => 'O valor precisa dar pelo menos 1 centavo por parcela.',
            'firstDueDate' => 'O 1º vencimento pode ser no máximo daqui a um ano.',
        ]);
    }
});

it('reads a yearly CET of any size', function () {
    // 1x due in a few days: the service accepts a monthly CET up to 1000%, the yearly one has 13 digits.
    Http::fake(['motor-credito.test/*' => Http::response(array_replace(motorSimulation(), ['cet_monthly' => '9.000000', 'cet_yearly' => '4500000000000.123456']), 200)]);

    $simulation = app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest());

    expect([$simulation->fromService, $simulation->cetYearly])->toBe([true, '4500000000000.123456']);
});

it('maps an IOF that does not converge to the amount field', function () {
    Http::fake(['motor-credito.test/*' => Http::response(motorProblem(422, 'invalid_input', [
        ['field' => 'iof_financed', 'code' => 'iof_not_converged', 'message' => 'envie iof_financed=false para pagar o IOF à vista'],
    ]), 422)]);

    expect(fn () => app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest()))
        ->toThrow(fn (InvalidLoan $invalid) => expect($invalid->errors)->toBe(['principal' => 'Não foi possível calcular o IOF desse valor; tente outro valor ou prazo.']));
});

it('keeps the service message for refusals this form does not know', function () {
    Http::fake(['motor-credito.test/*' => Http::response(motorProblem(422, 'invalid_input', [
        ['field' => 'monthly_rate', 'code' => 'something_new', 'message' => 'regra nova'],
    ]), 422)]);

    expect(fn () => app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest()))
        ->toThrow(fn (InvalidLoan $invalid) => expect($invalid->errors)->toBe(['rate' => 'Recusado pelo serviço de crédito: regra nova']));
});

it('calculates locally, without IOF and CET, when the service does not answer', function (Closure $response) {
    Http::fake(['motor-credito.test/*' => $response]);

    $simulation = app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest());

    expect($simulation->fellBack)->toBeTrue()
        ->and($simulation->fromService)->toBeFalse()
        ->and($simulation->iof)->toBeNull()
        ->and($simulation->cetMonthly)->toBeNull()
        ->and($simulation->installments[0]->payment->cents)->toBe(88849);
})->with([
    'fora do ar' => fn () => fn () => Http::failedConnection(),
    '503' => fn () => fn () => Http::response(motorProblem(503, 'http_503'), 503),
    'chave recusada' => fn () => fn () => Http::response(motorProblem(401, 'unauthorized'), 401),
    'corpo inesperado' => fn () => fn () => Http::response(['installments' => [['n' => 2]]], 200),
    'parcela sem centavos inteiros' => fn () => fn () => Http::response(array_replace_recursive(motorSimulation(), ['installments' => [['payment_cents' => '90677']]]), 200),
    'parcelas a menos que o prazo' => fn () => fn () => Http::response(array_replace(motorSimulation(), ['installments' => array_slice(motorSimulation()['installments'], 0, 11)]), 200),
    'amortizações não somam o financiado' => fn () => fn () => Http::response(array_replace(motorSimulation(), ['financed_cents' => 1_020_577]), 200),
    '422 sem erros por campo' => fn () => fn () => Http::response(motorProblem(422, 'invalid_input'), 422),
]);

it('falls back without a key, and never calls the service then', function () {
    config(['credit.motor_credito.key' => null]);
    Http::fake();

    expect(app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest())->fellBack)->toBeTrue();

    Http::assertNothingSent();
});

it('reports the outage instead of calculating locally when the fallback is off', function () {
    config(['credit.motor_credito.fallback' => false]);
    Http::fake(['motor-credito.test/*' => Http::response(motorProblem(503, 'http_503'), 503)]);

    expect(fn () => app(MotorCreditoLoanSimulator::class)->simulate(motorLoanRequest()))
        ->toThrow(CreditUnavailable::class, 'HTTP 503 http_503');
});
