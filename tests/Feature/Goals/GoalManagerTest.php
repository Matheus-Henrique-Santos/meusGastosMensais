<?php

use App\Livewire\Goals\GoalManager;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    $this->user = User::factory()->create();
});

it('sends guests to the login page', function () {
    $this->get(route('goals.index'))->assertRedirect(route('login'));
});

it('creates a goal and shows how much to save per month', function () {
    $this->actingAs($this->user)->get(route('goals.index'))->assertOk()->assertSee('Nenhuma meta ainda');

    Livewire::actingAs($this->user)->test(GoalManager::class)
        ->call('create')
        ->set('form.name', '  Viagem   de férias ')
        ->set('form.target', '1.000,00')
        ->set('form.dueOn', '2027-02-10')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Meta criada: Viagem de férias.')
        ->assertSee('R$ 333,34')
        ->assertSee('pelos próximos 3 meses');

    $goal = SavingsGoal::query()->sole();

    expect([$goal->user_id, $goal->target->cents, $goal->due_on?->toDateString(), $goal->account_id])
        ->toBe([$this->user->id, 100000, '2027-02-10', null]);
});

it('records contributions and withdrawals for goals without an account', function () {
    $goal = SavingsGoal::factory()->for($this->user)->create(['name' => 'Reserva', 'target' => Money::parse('600,00')]);

    Livewire::actingAs($this->user)->test(GoalManager::class)
        ->call('startContribution', $goal->id)
        ->set('contribution', '0,00')
        ->call('contribute')
        ->assertHasErrors('contribution')
        ->set('contribution', '700,00')
        ->call('contribute')
        ->assertSet('notice', 'Aporte de R$ 700,00 registrado em Reserva.')
        ->assertSee('Concluída')
        ->call('startContribution', $goal->id)
        ->set('contribution', '-150,00')
        ->call('contribute')
        ->assertSet('notice', 'Retirada de R$ 150,00 registrado em Reserva.')
        ->assertDontSee('Concluída')
        ->assertSee('R$ 550,00');
});

it('ties a goal to one of the person\'s own active, non-card accounts only', function () {
    $component = Livewire::actingAs($this->user)->test(GoalManager::class)
        ->call('create')
        ->set('form.name', 'Notebook')
        ->set('form.target', '5.000,00');

    foreach ([
        Account::factory()->create(),
        Account::factory()->for($this->user)->archived()->create(),
        Account::factory()->for($this->user)->creditCard()->create(),
    ] as $invalid) {
        $component->set('form.accountId', (string) $invalid->id)->call('save')->assertHasErrors('form.accountId');
    }

    $savings = Account::factory()->for($this->user)->create(['name' => 'Poupança', 'opening_balance' => Money::parse('1.250,00')]);

    $component->set('form.accountId', (string) $savings->id)->call('save')->assertHasNoErrors()
        ->assertSee('Saldo de Poupança')
        ->assertSee('R$ 1.250,00')
        ->assertDontSee('Registrar aporte');
});

it('refuses deadlines in the past and empty targets', function () {
    Livewire::actingAs($this->user)->test(GoalManager::class)
        ->call('create')
        ->set('form.name', 'Viagem')
        ->set('form.target', '0,00')
        ->set('form.dueOn', '2026-12-14')
        ->call('save')
        ->assertHasErrors(['form.target', 'form.dueOn']);

    expect(SavingsGoal::query()->exists())->toBeFalse();
});

it('edits and deletes goals', function () {
    $goal = SavingsGoal::factory()->for($this->user)->create(['name' => 'Viagem', 'target' => Money::parse('2.000,00')]);

    Livewire::actingAs($this->user)->test(GoalManager::class)
        ->call('edit', $goal->id)
        ->assertSet('form.target', '2.000,00')
        ->set('form.target', '2.500,00')
        ->call('save')
        ->assertSet('notice', 'Meta atualizada: Viagem.')
        ->call('delete', $goal->id)
        ->assertSee('Nenhuma meta ainda');

    expect(SavingsGoal::query()->exists())->toBeFalse();
});

it('hides goals of other people behind a 404', function () {
    $other = SavingsGoal::factory()->create();

    foreach (['edit', 'delete', 'startContribution'] as $action) {
        Livewire::actingAs($this->user)->test(GoalManager::class)->call($action, $other->id)->assertNotFound();
    }

    expect($other->fresh())->not->toBeNull()
        ->and($other->contributions()->exists())->toBeFalse();
});
