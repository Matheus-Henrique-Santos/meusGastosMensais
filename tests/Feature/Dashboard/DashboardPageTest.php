<?php

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));

    $this->user = User::factory()->create(['name' => 'Ana Souza']);
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente', 'opening_balance' => Money::parse('1.000,00')]);
    $home = Category::factory()->for($this->user)->create(['name' => 'Moradia']);

    foreach ([
        ['-1.200,00', '2026-12-10', true, 'Aluguel', $home->id],
        ['-90,00', '2026-12-12', false, 'Internet atrasada', $home->id],
        ['-999,00', '2026-12-30', false, 'Fora da janela', null],
    ] as [$amount, $date, $paid, $description, $category]) {
        Transaction::factory()->for($this->account)->create([
            'user_id' => $this->user->id,
            'category_id' => $category,
            'type' => TransactionType::Expense,
            'amount' => Money::parse($amount),
            'occurred_on' => $date,
            'paid' => $paid,
            'description' => $description,
        ]);
    }
});

it('sends guests to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

it('renders the overview with its charts and accessible tables', function () {
    $this->actingAs($this->user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Olá, Ana')
        ->assertSee('-R$ 200,00')
        ->assertSee('Receitas e despesas pagas nos últimos 6 meses')
        ->assertSee('<caption>Fluxo de caixa por mês</caption>', false)
        ->assertSee('Saldo de R$ 1.000,00 em 16/11 para -R$ 200,00 em 15/12')
        ->assertSee('Moradia')
        ->assertSee('Internet atrasada')
        ->assertSee('Corrente · atrasado')
        ->assertDontSee('Fora da janela');
});

it('shows a starting point to someone without accounts', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Seu painel está pronto')
        ->assertSee('Cadastrar a primeira conta')
        ->assertDontSee('Fluxo de caixa');
});
