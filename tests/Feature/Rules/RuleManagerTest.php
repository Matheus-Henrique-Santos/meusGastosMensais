<?php

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Livewire\Rules\RuleManager;
use App\Models\Account;
use App\Models\Budget;
use App\Models\CategorizationRule;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use App\Support\Money;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->transport = Category::factory()->for($this->user)->create(['name' => 'Transporte', 'kind' => CategoryKind::Expense]);
});

it('sends guests to the login page', function () {
    $this->get(route('rules.index'))->assertRedirect(route('login'));
});

it('creates, edits and deletes rules', function () {
    $component = Livewire::actingAs($this->user)->test(RuleManager::class)
        ->assertSee('Nenhuma regra ainda')
        ->call('create')
        ->set('form.contains', '  uber   trip ')
        ->set('form.categoryId', (string) $this->transport->id)
        ->set('form.minAmount', '5,00')
        ->set('form.maxAmount', '150,00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Regra criada: "uber trip".')
        ->assertSee('R$ 150,00');

    $rule = CategorizationRule::query()->sole();

    expect([$rule->user_id, $rule->contains, $rule->min_amount?->cents, $rule->max_amount?->cents, $rule->account_id])
        ->toBe([$this->user->id, 'uber trip', 500, 15000, null]);

    $component->call('edit', $rule->id)
        ->assertSet('form.minAmount', '5,00')
        ->set('form.accountId', (string) $this->account->id)
        ->set('form.priority', '5')
        ->call('save')
        ->assertSee('prioridade 5');

    expect($rule->fresh()->account_id)->toBe($this->account->id);

    $component->call('delete', $rule->id);

    expect(CategorizationRule::query()->count())->toBe(0);
});

it('validates the rule', function (string $field, string $value, string $message) {
    Livewire::actingAs($this->user)->test(RuleManager::class)
        ->call('create')
        ->set('form.contains', 'uber')
        ->set('form.categoryId', (string) $this->transport->id)
        ->set("form.{$field}", $value)
        ->call('save')
        ->assertHasErrors(["form.{$field}" => $message]);
})->with([
    ['contains', 'a', 'Use pelo menos 2 caracteres.'],
    ['categoryId', '', 'Escolha a categoria.'],
    ['maxAmount', 'muito', 'Informe um valor em reais, como 12,50 ou 1.234,56.'],
    ['priority', '101', 'A prioridade vai de 0 a 100.'],
]);

it('refuses a maximum below the minimum and categories or accounts of someone else', function () {
    $component = Livewire::actingAs($this->user)->test(RuleManager::class)
        ->call('create')
        ->set('form.contains', 'uber')
        ->set('form.categoryId', (string) Category::factory()->create()->id)
        ->set('form.accountId', (string) Account::factory()->create()->id)
        ->set('form.minAmount', '50,00')
        ->set('form.maxAmount', '10,00')
        ->call('save')
        ->assertHasErrors([
            'form.categoryId' => 'Escolha uma das suas categorias.',
            'form.accountId' => 'Escolha uma das suas contas.',
            'form.maxAmount' => 'O valor máximo precisa ser maior ou igual ao mínimo.',
        ]);

    expect(CategorizationRule::query()->count())->toBe(0);
});

it('applies the rules to entries without a category', function () {
    CategorizationRule::factory()->for($this->user)->for($this->transport)->create(['contains' => 'uber']);
    Transaction::factory()->for($this->account)->create(['user_id' => $this->user->id, 'description' => 'UBER *TRIP']);
    Transaction::factory()->for($this->account)->create(['user_id' => $this->user->id, 'description' => 'Padaria']);

    Livewire::actingAs($this->user)->test(RuleManager::class)
        ->assertSee('Aplicar aos 2 sem categoria')
        ->call('apply')
        ->assertSet('notice', '1 lançamento foi categorizado.')
        ->assertSee('Aplicar aos 1 sem categoria');
});

it('starts a rule from a transaction of the signed in user only', function () {
    $transaction = Transaction::factory()->for($this->account)->create(['user_id' => $this->user->id, 'description' => 'IFOOD *RESTAURANTE', 'category_id' => $this->transport->id]);

    Livewire::actingAs($this->user)->withQueryParams(['lancamento' => $transaction->id])->test(RuleManager::class)
        ->assertSet('showModal', true)
        ->assertSet('form.contains', 'IFOOD *RESTAURANTE')
        ->assertSet('form.categoryId', (string) $this->transport->id)
        ->assertSet('form.accountId', (string) $this->account->id);

    $this->actingAs(User::factory()->create())
        ->get(route('rules.index', ['lancamento' => $transaction->id]))
        ->assertNotFound();
});

it('answers 404 for rules of another user', function (string $action) {
    $rule = CategorizationRule::factory()->create();

    Livewire::actingAs($this->user)->test(RuleManager::class)
        ->call($action, $rule->id)
        ->assertNotFound();

    expect($rule->fresh())->not->toBeNull();
})->with(['edit', 'delete']);

it('warns about the budget that the rules just filled', function () {
    Notification::fake();
    Budget::factory()->for($this->transport)->create(['user_id' => $this->user->id, 'month' => '2026-11-01', 'amount' => Money::parse('100,00')]);
    CategorizationRule::factory()->for($this->user)->for($this->transport)->create(['contains' => 'uber']);
    Transaction::factory()->for($this->account)->create([
        'user_id' => $this->user->id,
        'description' => 'UBER *TRIP',
        'type' => TransactionType::Expense,
        'amount' => Money::parse('-120,00'),
        'occurred_on' => '2026-11-15',
        'paid' => true,
    ]);

    Livewire::actingAs($this->user)->test(RuleManager::class)->call('apply');

    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn (BudgetThresholdReached $alert) => $alert->month === '2026-11' && $alert->threshold === 100);
});
