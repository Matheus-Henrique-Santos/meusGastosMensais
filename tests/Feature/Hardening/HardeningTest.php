<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\ConnectionStatus;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Import\StatementLine;
use App\Livewire\Accounts\AccountManager;
use App\Livewire\Imports\ImportStatement;
use App\Livewire\Recurring\RecurringManager;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoFinances;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
    Notification::fake();
    $this->user = User::factory()->create(['name' => 'Ana']);
});

afterEach(function () {
    app()['env'] = 'testing';
});

function hardeningEntry(User $user, Account $account, string $amount, ?User $actor = null): Transaction
{
    return app(Ledger::class)->save($user, new Entry(TransactionType::Expense, Money::parse($amount), CarbonImmutable::today(), 'Compra', $account->id), null, $actor);
}

it('caps login attempts per IP across different logins', function () {
    foreach (range(1, 20) as $attempt) {
        $this->post(route('login.store'), ['login' => "pessoa{$attempt}@example.com", 'password' => 'errada'])
            ->assertSessionHasErrors('login');
    }

    $this->post(route('login.store'), ['login' => 'outra@example.com', 'password' => 'errada'])
        ->assertTooManyRequests();
});

it('never seeds the demo or development logins in production', function () {
    app()['env'] = 'production';

    (new DatabaseSeeder)->run(app(DemoFinances::class));

    expect(User::query()->where('email', 'demo@meusgastos.test')->exists())->toBeFalse()
        ->and(User::query()->whereRaw('lower(username) = ?', ['matheus'])->exists())->toBeFalse();
});

it('keeps the first occurrence of a recurrence within a year back', function (string $startsOn, bool $valid) {
    $account = Account::factory()->for($this->user)->create();

    $component = Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('create')
        ->set('form.description', 'Academia')
        ->set('form.amount', '99,90')
        ->set('form.accountId', (string) $account->id)
        ->set('form.frequency', 'weekly')
        ->set('form.startsOn', $startsOn)
        ->call('save');

    $valid ? $component->assertHasNoErrors() : $component->assertHasErrors('form.startsOn');

    // A whole year of weekly entries is written in blocks.
    expect(Transaction::query()->count())->toBe($valid ? 57 : 0);
})->with([
    '1900' => ['1900-01-01', false],
    'a day too old' => ['2025-12-04', false],
    'one year back' => ['2025-12-05', true],
    'too far ahead' => ['2032-01-01', false],
]);

it('lets an old recurrence be edited without moving its start', function () {
    $account = Account::factory()->for($this->user)->create();
    $recurring = RecurringTransaction::factory()->for($this->user)->create([
        'account_id' => $account->id,
        'category_id' => null,
        'starts_on' => '2023-01-10',
        'generated_through' => '2027-01-04',
    ]);

    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('edit', $recurring->id)
        ->set('form.description', 'Aluguel novo')
        ->call('save')
        ->assertHasNoErrors();

    expect($recurring->fresh()->description)->toBe('Aluguel novo');
});

it('does not turn an account with entries into a card, or a card back, nor move its closing day', function () {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3)->create(['name' => 'Cartão']);
    $checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    hardeningEntry($this->user, $card, '50,00');
    hardeningEntry($this->user, $checking, '50,00');

    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('edit', $card->id)
        ->set('form.closingDay', '20')
        ->call('save')
        ->assertHasErrors(['form.closingDay' => 'O cartão já tem compras em faturas, então o dia do fechamento não pode mudar.'])
        ->set('form.closingDay', '3')
        ->set('form.type', 'checking')
        ->call('save')
        ->assertHasErrors('form.type')
        ->set('form.type', 'credit_card')
        ->set('form.dueDay', '15')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('edit', $checking->id)
        ->set('form.type', 'credit_card')
        ->set('form.closingDay', '3')
        ->set('form.dueDay', '10')
        ->set('form.creditLimit', '1.000,00')
        ->call('save')
        ->assertHasErrors('form.type')
        ->set('form.type', 'savings')
        ->call('save')
        ->assertHasNoErrors();

    expect($card->fresh()->closing_day)->toBe(3)
        ->and($card->fresh()->due_day)->toBe(15)
        ->and($checking->fresh()->type->value)->toBe('savings');
});

it('marks the connection as failing when the ledger refuses a synced movement', function () {
    $account = Account::factory()->for($this->user)->create();
    $connection = BankConnection::factory()->for($this->user)->create();
    $link = new BankAccountLink(['external_account_id' => 'checking', 'name' => 'Conta corrente', 'mask' => '•••• 0001']);
    $link->connection()->associate($connection);
    $link->account()->associate($account);
    $link->save();

    app()->bind(FakeAggregator::class, fn () => new class extends FakeAggregator
    {
        public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
        {
            return [
                new StatementLine(CarbonImmutable::today(), Money::fromCents(-1500), 'Café', 'ok-1'),
                new StatementLine(CarbonImmutable::today(), Money::fromCents(-100_000_000_000), 'Valor absurdo', 'big-1'),
            ];
        }
    });

    expect(app(BankSync::class)->sync($connection))->toBe(0);

    $connection->refresh();

    expect($connection->status)->toBe(ConnectionStatus::Failing)
        ->and($connection->last_error)->toContain('Conta corrente')->toContain('R$ 999.999.999,99')
        ->and(Transaction::query()->count())->toBe(0)
        ->and($link->fresh()->synced_through)->toBeNull();
});

it('shows an amount over the cap in an imported file on the file field', function () {
    $account = Account::factory()->for($this->user)->create();
    $ofx = str_replace('<TRNAMT>5000.00', '<TRNAMT>1000000000.00', (string) file_get_contents(base_path('tests/Fixtures/statements/extrato-sgml.ofx')));

    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $account->id)
        ->set('file', UploadedFile::fake()->createWithContent('grande.ofx', $ofx))
        ->call('analyze')
        ->call('confirm')
        ->assertHasErrors('file')
        ->assertHasNoErrors('accountId');

    expect(Transaction::query()->count())->toBe(0);
});
