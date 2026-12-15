<?php

use App\Enums\TransactionType;
use App\Livewire\Credit\SimulateLoan;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00'));
    $this->user = User::factory()->create();
});

function income(User $user, string $on, int $cents, bool $paid = true): void
{
    $account = Account::factory()->for($user)->create();
    Transaction::factory()->for($account)->create([
        'user_id' => $user->id, 'type' => TransactionType::Income, 'amount' => Money::fromCents($cents), 'occurred_on' => $on, 'paid' => $paid,
    ]);
}

it('sends guests to the login page', function () {
    $this->get(route('credit.simulator'))->assertRedirect(route('login'));
});

it('starts from the average paid income of the last three full months', function () {
    income($this->user, '2026-10-05', 600_000);
    income($this->user, '2026-11-05', 450_000);
    income($this->user, '2026-12-05', 450_000);
    income($this->user, '2026-12-20', 999_999, paid: false);   // not received
    income($this->user, '2026-09-30', 999_999);                // older than three months
    income($this->user, '2027-01-01', 999_999);                // current month
    income(User::factory()->create(), '2026-12-05', 999_999);  // someone else

    $this->actingAs($this->user)->get(route('credit.simulator'))
        ->assertOk()
        ->assertSee('Simular empréstimo')
        ->assertSee('Preencha valor, prazo e juros');

    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->assertSet('income', '5.000,00')
        ->assertSet('firstDueDate', '2027-02-01');
});

it('leaves the income empty without paid income', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)->assertSet('income', '');
});

it('averages over the months that had income and ignores credits on cards', function () {
    income($this->user, '2026-12-05', 450_000);
    $card = Account::factory()->for($this->user)->creditCard()->create();
    Transaction::factory()->for($card)->create([
        'user_id' => $this->user->id, 'type' => TransactionType::Income, 'amount' => Money::fromCents(999_999), 'occurred_on' => '2026-11-10',
    ]);

    Livewire::actingAs($this->user)->test(SimulateLoan::class)->assertSet('income', '4.500,00');
});

it('clears the previous result when the new values are invalid', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('rate', '1')
        ->call('simulate')
        ->assertSet('result.first', fn ($value) => is_string($value))
        ->set('term', '0')
        ->call('simulate')
        ->assertHasErrors('term')
        ->assertSet('result', null);
});

it('simulates locally and shows how much of the income the installment takes', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('term', '12')
        ->set('rate', '1')
        ->set('firstDueDate', '2027-01-31')
        ->set('income', '5.000,00')
        ->call('simulate')
        ->assertHasNoErrors()
        ->assertSet('result.first', 'R$ 888,49')
        ->assertSet('result.fromService', false)
        ->assertSee('Esta conta considera só os juros')
        ->assertSee('17,8%')
        ->assertDontSee('acima dos 30%')
        ->assertSet('result.cetMonthly', null)
        ->assertSee('R$ 10.000,00 em 12x a 1% a.m.')
        ->assertSee('31/12/2027')
        ->assertSee('R$ 10.661,86');
});

it('warns when the heaviest installment takes more than 30% of the income', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('term', '12')
        ->set('rate', '1')
        ->set('method', 'SAC')
        ->set('firstDueDate', '2027-01-31')
        ->set('income', '3.000,00')
        ->call('simulate')
        ->assertSet('result.largest', 'R$ 933,33')
        ->assertSee('<strong>31,1%</strong>', false)
        ->assertSee('acima dos 30%');
});

it('explains what is wrong in each field', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '')
        ->set('term', '421')
        ->set('rate', '25')
        ->set('firstDueDate', '2026-12-31')
        ->set('income', 'muito')
        ->call('simulate')
        ->assertHasErrors(['principal' => 'required', 'term', 'rate', 'firstDueDate', 'income'])
        ->assertSet('result', null)
        ->set('principal', '0,10')
        ->set('term', '12')
        ->set('rate', '1,5')
        ->set('firstDueDate', '2028-01-02')
        ->set('income', '')
        ->call('simulate')
        ->assertHasErrors(['principal', 'firstDueDate'])
        ->assertSee('O valor precisa dar pelo menos 1 centavo por parcela.')
        ->assertSee('O 1º vencimento pode ser no máximo daqui a um ano.');
});

it('shows IOF and CET from motor-credito', function () {
    config(['credit.driver' => 'motor-credito', 'credit.motor_credito.url' => 'http://motor-credito.test', 'credit.motor_credito.key' => 'mc_dev_matheus_123']);
    Http::fake(['motor-credito.test/v1/simulations' => Http::response(motorSimulation(), 200)]);

    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('term', '12')
        ->set('rate', '1')
        ->set('firstDueDate', '2027-01-31')
        ->call('simulate')
        ->assertHasNoErrors()
        ->assertSet('result.fromService', true)
        ->assertSee('1,318% a.m.')
        ->assertSee('17,270% a.a.')
        ->assertSee('IOF de')
        ->assertSee('R$ 205,76')
        ->assertDontSee('Esta conta considera só os juros')
        ->assertSee('Informe a renda mensal para ver.');
});

it('shows the service refusals on the form and the outage as a message', function () {
    config(['credit.driver' => 'motor-credito', 'credit.motor_credito.url' => 'http://motor-credito.test', 'credit.motor_credito.key' => 'mc_dev_matheus_123', 'credit.motor_credito.fallback' => false]);
    Http::fakeSequence('motor-credito.test/*')
        ->push(motorProblem(422, 'invalid_input', [['field' => 'term_months', 'code' => 'out_of_range', 'message' => 'deve estar entre 1 e 420']]), 422)
        ->push(motorProblem(503, 'http_503'), 503);

    $component = Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('rate', '1')
        ->call('simulate')
        ->assertHasErrors(['term'])
        ->assertSee('O prazo vai de 1 a 420 meses.');

    $component->call('simulate')
        ->assertSet('result', null)
        ->assertSet('problem', 'O serviço de crédito não respondeu. Tente de novo em instantes.');
});

it('tells when the service did not answer and the schedule was calculated here', function () {
    config(['credit.driver' => 'motor-credito', 'credit.motor_credito.url' => 'http://motor-credito.test', 'credit.motor_credito.key' => 'mc_dev_matheus_123']);
    Http::fake(['motor-credito.test/*' => Http::response(motorProblem(503, 'http_503'), 503)]);

    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('rate', '1')
        ->set('firstDueDate', '2027-01-31')
        ->call('simulate')
        ->assertSet('result.fellBack', true)
        ->assertSee('Não conseguimos calcular IOF e CET agora');
});

it('links the simulator in the navigation', function () {
    $this->actingAs($this->user)->get(route('dashboard'))->assertSee(route('credit.simulator'));
});

it('describes the income field by its hint and re-renders the result on each simulation', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->assertSeeHtml('aria-describedby="loan-income-hint"')
        ->set('principal', '10.000,00')
        ->set('rate', '1')
        ->call('simulate')
        ->assertSet('runs', 1)
        ->assertSeeHtml('wire:key="loan-result-1"')
        ->call('simulate')
        ->assertSet('runs', 2)
        ->set('income', 'muito')
        ->call('simulate')
        ->assertSet('runs', 2)
        ->assertSeeHtml('aria-invalid="true" aria-describedby="loan-income-hint erro-income"');
});

it('limits how many simulations one person runs per minute', function () {
    $component = Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('rate', '1');

    // Invalid values do not use up the quota.
    $component->set('term', '0')->call('simulate')->assertHasErrors('term')->set('term', '12');

    for ($i = 0; $i < SimulateLoan::SIMULATIONS_PER_MINUTE; $i++) {
        $component->call('simulate')->assertSet('problem', null);
    }

    $component->call('simulate')
        ->assertSet('result', null)
        ->assertSet('problem', fn (?string $problem) => (bool) preg_match('/^Muitas simulações seguidas\. Espere \d+ segundos? e tente de novo\.$/u', (string) $problem));

    // Someone else is not affected, and the limit resets after a minute.
    Livewire::actingAs(User::factory()->create())->test(SimulateLoan::class)
        ->set('principal', '10.000,00')->set('rate', '1')->call('simulate')
        ->assertSet('result.first', fn ($value) => is_string($value));

    $this->actingAs($this->user);
    $component->call('simulate')->assertSet('result', null);

    $this->travel(61)->seconds();
    $component->call('simulate')->assertSet('problem', null)->assertSet('result.first', fn ($value) => is_string($value));
});

it('gives the result a focusable heading that already reads the numbers', function () {
    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('term', '12')
        ->set('rate', '1')
        ->set('firstDueDate', '2027-01-31')
        ->set('income', '5.000,00')
        ->call('simulate')
        ->assertSeeHtml('<h3 x-ref="summary" tabindex="-1"')
        ->assertSee('parcela de R$ 888,49, total de R$ 10.661,86, 17,8% da renda.')
        ->assertSee('data-scroll-hint', false);
});

it('repeats the notice next to the empty result, close to the button on a phone', function () {
    $limited = 'loan-simulations:'.$this->user->id;

    for ($i = 0; $i < SimulateLoan::SIMULATIONS_PER_MINUTE; $i++) {
        RateLimiter::hit($limited);
    }

    Livewire::actingAs($this->user)->test(SimulateLoan::class)
        ->set('principal', '10.000,00')
        ->set('rate', '1')
        ->call('simulate')
        ->assertSee('Sem resultado. Muitas simulações seguidas.');
});
