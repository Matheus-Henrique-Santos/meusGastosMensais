<?php

use App\Api\IssueApiToken;
use App\Enums\ApiAbility;
use App\Enums\CategoryKind;
use App\Enums\HouseholdRole;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Households\Households;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    Notification::fake();
    $this->user = User::factory()->create(['name' => 'Ana']);
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente', 'opening_balance' => Money::parse('1.000,00')]);
    $this->savings = Account::factory()->for($this->user)->create(['name' => 'Poupança', 'opening_balance' => Money::zero()]);
    $this->food = Category::factory()->for($this->user)->create(['name' => 'Alimentação', 'kind' => CategoryKind::Expense]);
    $this->salary = Category::factory()->for($this->user)->create(['name' => 'Salário', 'kind' => CategoryKind::Income]);
});

/**
 * @param  list<ApiAbility>  $abilities
 */
function apiBearer(User $user, array $abilities): string
{
    return app(IssueApiToken::class)->handle($user, 'Teste', $abilities, 30)->plainTextToken;
}

function apiRecord(User $user, Account $account, TransactionType $type, string $amount, string $date, ?Category $category = null): Transaction
{
    return app(Ledger::class)->save($user, new Entry($type, Money::parse($amount), CarbonImmutable::parse($date), 'Teste', $account->id, $category?->id));
}

it('needs a valid, unrevoked, unexpired token: a browser session is not enough', function () {
    $this->getJson('/api/v1/accounts')->assertUnauthorized();
    $this->actingAs($this->user)->getJson('/api/v1/accounts')->assertUnauthorized();
    $this->withToken('1|mg_inventado')->getJson('/api/v1/accounts')->assertUnauthorized();

    $token = app(IssueApiToken::class)->handle($this->user, 'Script', [ApiAbility::AccountsRead], 30);
    $this->withToken($token->plainTextToken)->getJson('/api/v1/accounts')->assertOk();

    $token->accessToken->delete();
    app('auth')->forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/accounts')->assertUnauthorized();

    $expiring = apiBearer($this->user, [ApiAbility::AccountsRead]);
    $this->travel(31)->days();
    app('auth')->forgetGuards();
    $this->withToken($expiring)->getJson('/api/v1/accounts')->assertUnauthorized();
});

it('answers 403 when the token lacks the ability, even for the person\'s own data', function () {
    $token = apiBearer($this->user, [ApiAbility::AccountsRead]);

    $this->withToken($token)->getJson('/api/v1/transactions')->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/transactions', [])->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/budgets')->assertForbidden();
});

it('lists accounts with balances in cents, without archived ones unless asked', function () {
    apiRecord($this->user, $this->checking, TransactionType::Expense, '250,00', '2026-12-10', $this->food);
    Account::factory()->for($this->user)->archived()->create(['name' => 'Antiga']);
    Account::factory()->create(['name' => 'De outra pessoa']);
    $token = apiBearer($this->user, [ApiAbility::AccountsRead]);

    $this->withToken($token)->getJson('/api/v1/accounts')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'Corrente')
        ->assertJsonPath('data.0.balance', 75000)
        ->assertJsonPath('data.0.opening_balance', 100000)
        ->assertJsonPath('data.0.access', 'owner')
        ->assertJsonPath('data.1.name', 'Poupança');

    $this->withToken($token)->getJson('/api/v1/accounts?archived=1')->assertJsonCount(3, 'data');
});

it('answers 404 for someone else\'s account or transaction', function () {
    $stranger = User::factory()->create();
    $theirAccount = Account::factory()->for($stranger)->create();
    $theirTransaction = apiRecord($stranger, $theirAccount, TransactionType::Income, '10,00', '2026-12-01');
    $token = apiBearer($this->user, [ApiAbility::AccountsRead, ApiAbility::TransactionsRead]);

    $this->withToken($token)->getJson("/api/v1/accounts/{$theirAccount->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/transactions/{$theirTransaction->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/transactions?account_id={$theirAccount->id}")->assertNotFound();
});

it('lists the month\'s transactions with filters and pagination', function () {
    apiRecord($this->user, $this->checking, TransactionType::Income, '5.000,00', '2026-12-05', $this->salary);
    apiRecord($this->user, $this->checking, TransactionType::Expense, '30,00', '2026-12-08', $this->food);
    apiRecord($this->user, $this->checking, TransactionType::Expense, '45,50', '2026-12-09', $this->food);
    apiRecord($this->user, $this->checking, TransactionType::Expense, '99,00', '2026-11-20', $this->food);
    $token = apiBearer($this->user, [ApiAbility::TransactionsRead]);

    $this->withToken($token)->getJson('/api/v1/transactions')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.occurred_on', '2026-12-09')
        ->assertJsonPath('data.0.amount', -4550)
        ->assertJsonPath('data.0.category.name', 'Alimentação')
        ->assertJsonPath('data.0.created_by.name', 'Ana')
        ->assertJsonPath('meta.total', 3);

    $this->withToken($token)->getJson('/api/v1/transactions?month=2026-12&type=expense&per_page=1')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.last_page', 2);

    $this->withToken($token)->getJson('/api/v1/transactions?month=2026-11')->assertJsonCount(1, 'data');
    $this->withToken($token)->getJson("/api/v1/transactions?category_id={$this->salary->id}")->assertJsonCount(1, 'data');
    $this->withToken($token)->getJson('/api/v1/transactions?month=2026-13')->assertUnprocessable()->assertJsonValidationErrors('month');
});

it('creates transactions through the ledger, with the sign set by the type', function () {
    $token = apiBearer($this->user, [ApiAbility::TransactionsWrite]);

    $this->withToken($token)->postJson('/api/v1/transactions', [
        'type' => 'expense',
        'amount' => 12345,
        'occurred_on' => '2026-12-14',
        'description' => 'Mercado',
        'account_id' => $this->checking->id,
        'category_id' => $this->food->id,
    ])->assertCreated()
        ->assertJsonPath('data.amount', -12345)
        ->assertJsonPath('data.paid', true)
        ->assertJsonPath('data.created_by.name', 'Ana');

    $this->withToken($token)->postJson('/api/v1/transactions', [
        'type' => 'transfer',
        'amount' => 50000,
        'occurred_on' => '2026-12-14',
        'description' => 'Guardar',
        'account_id' => $this->checking->id,
        'to_account_id' => $this->savings->id,
    ])->assertCreated()->assertJsonPath('data.amount', -50000);

    expect(Transaction::query()->where('account_id', $this->savings->id)->sole()->amount->cents)->toBe(50000);
});

it('rejects invalid transactions with 422 and the field that is wrong', function (Closure $payload, string $field) {
    $token = apiBearer($this->user, [ApiAbility::TransactionsWrite]);
    $valid = ['type' => 'expense', 'amount' => 1000, 'occurred_on' => '2026-12-14', 'description' => 'X', 'account_id' => $this->checking->id];

    $this->withToken($token)->postJson('/api/v1/transactions', array_merge($valid, $payload($this)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(Transaction::query()->count())->toBe(0);
})->with([
    'zero amount' => [fn () => ['amount' => 0], 'amount'],
    'decimal amount' => [fn () => ['amount' => '10,50'], 'amount'],
    'bad date' => [fn () => ['occurred_on' => '14/12/2026'], 'occurred_on'],
    'unknown type' => [fn () => ['type' => 'refund'], 'type'],
    'transfer without destination' => [fn () => ['type' => 'transfer'], 'to_account_id'],
    'income category on expense' => [fn ($test) => ['category_id' => $test->salary->id], 'category_id'],
    'someone else\'s account' => [fn () => ['account_id' => Account::factory()->create()->id], 'account_id'],
    'someone else\'s category' => [fn () => ['category_id' => Category::factory()->create()->id], 'category_id'],
]);

it('respects household roles on shared accounts', function () {
    $households = app(Households::class);
    $owner = User::factory()->create(['email' => 'dona@example.com']);
    $households->create($owner, 'Casa');
    $households->accept($this->user, $households->invite($owner, $this->user->email, HouseholdRole::Member));
    $shared = Account::factory()->for($owner)->create(['name' => 'Conta da casa']);
    $households->share($owner, $shared, true);
    $ownersFood = Category::factory()->for($owner)->create(['kind' => CategoryKind::Expense]);
    $token = apiBearer($this->user, [ApiAbility::AccountsRead, ApiAbility::TransactionsRead, ApiAbility::TransactionsWrite]);

    $this->withToken($token)->getJson('/api/v1/accounts')
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.2.name', 'Conta da casa')
        ->assertJsonPath('data.2.access', 'household')
        ->assertJsonPath('data.2.household_role', 'member');

    $payload = ['type' => 'expense', 'amount' => 8000, 'occurred_on' => '2026-12-14', 'description' => 'Feira', 'account_id' => $shared->id, 'category_id' => $ownersFood->id];

    $this->withToken($token)->postJson('/api/v1/transactions', [...$payload, 'type' => 'transfer', 'to_account_id' => $this->checking->id, 'category_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('type');

    $this->withToken($token)->postJson('/api/v1/transactions', $payload)->assertCreated();
    $created = Transaction::query()->sole();
    expect([$created->user_id, $created->created_by])->toBe([$owner->id, $this->user->id]);

    $this->withToken($token)->getJson("/api/v1/transactions?account_id={$shared->id}")->assertOk()->assertJsonCount(1, 'data');
    $this->withToken($token)->getJson("/api/v1/transactions/{$created->id}")->assertOk()->assertJsonPath('data.created_by.id', $this->user->id);

    $households->changeRole($owner, $this->user->membership()->firstOrFail()->id, HouseholdRole::Viewer);
    $this->withToken($token)->postJson('/api/v1/transactions', $payload)->assertForbidden();
});

it('reports the month\'s budgets', function () {
    Budget::factory()->for($this->user)->create(['category_id' => $this->food->id, 'month' => '2026-12-01', 'amount' => Money::parse('500,00')]);
    apiRecord($this->user, $this->checking, TransactionType::Expense, '420,00', '2026-12-10', $this->food);
    $token = apiBearer($this->user, [ApiAbility::BudgetsRead]);

    $this->withToken($token)->getJson('/api/v1/budgets?month=2026-12')
        ->assertOk()
        ->assertJsonPath('month', '2026-12')
        ->assertJsonPath('data.0.category.name', 'Alimentação')
        ->assertJsonPath('data.0.planned', 50000)
        ->assertJsonPath('data.0.spent', 42000)
        ->assertJsonPath('data.0.remaining', 8000)
        ->assertJsonPath('data.0.percent', 84)
        ->assertJsonPath('data.0.status', 'warning');

    $this->withToken($token)->getJson('/api/v1/budgets?month=2027-01')->assertJsonCount(0, 'data');
});

it('limits each token to 60 requests a minute', function () {
    $token = apiBearer($this->user, [ApiAbility::AccountsRead]);

    for ($i = 0; $i < 60; $i++) {
        $this->withToken($token)->getJson('/api/v1/accounts')->assertOk();
    }

    $this->withToken($token)->getJson('/api/v1/accounts')->assertTooManyRequests();
});

it('refuses through the API an invoice already paid or one from another person\'s card', function () {
    $token = apiBearer($this->user, [ApiAbility::TransactionsWrite]);
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10, limit: '1.000,00')->create();
    app(Ledger::class)->purchase($this->user, new Entry(TransactionType::Expense, Money::parse('50,00'), CarbonImmutable::parse('2026-11-20'), 'Fone', $card->id, $this->food->id));
    $invoice = $card->invoices()->orderBy('reference_month')->firstOrFail(); // December, closed on the 3rd
    $payment = [
        'type' => 'transfer',
        'amount' => 5000,
        'occurred_on' => '2026-12-14',
        'description' => 'Pagamento fatura',
        'account_id' => $this->checking->id,
        'to_account_id' => $card->id,
        'invoice_id' => $invoice->id,
    ];

    $this->withToken($token)->postJson('/api/v1/transactions', $payment)->assertCreated();
    $this->withToken($token)->postJson('/api/v1/transactions', $payment)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['invoice_id' => 'já está paga']);

    $stranger = User::factory()->create();
    $theirCard = Account::factory()->for($stranger)->creditCard(closingDay: 3, dueDay: 10, limit: '1.000,00')->create();
    app(Ledger::class)->purchase($stranger, new Entry(TransactionType::Expense, Money::parse('50,00'), CarbonImmutable::parse('2026-11-20'), 'Fone', $theirCard->id));
    $theirInvoice = $theirCard->invoices()->firstOrFail();

    $this->withToken($token)->postJson('/api/v1/transactions', [...$payment, 'invoice_id' => $theirInvoice->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('invoice_id');
});
