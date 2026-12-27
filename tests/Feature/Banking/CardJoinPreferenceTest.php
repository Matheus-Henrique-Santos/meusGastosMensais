<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Imports\ImportStatement;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\CategorizationRule;
use App\Models\Category;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
| Two lines of the bank account with the amount of the invoice: "FATURA LUZ" (the power
| company) and "PAG FATURA CARTAO AZUL". The first of the file used to take the payment of the
| card, and the real one stayed an expense. The line that names the card goes first now; without
| a name, the one dated closest to the payment; the other is the expense it says.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    $this->bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas', 'kind' => CategoryKind::Expense]);
    CategorizationRule::factory()->for($this->user)->for($this->bills)->create(['contains' => 'fatura']);

    app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse('700,00'),
        occurredOn: CarbonImmutable::parse('2026-11-20'),
        description: 'Loja',
        accountId: $this->card->id,
    ));
    app(StatementImporter::class)->import($this->user, $this->card, [
        new StatementLine(CarbonImmutable::parse('2026-12-11'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO'),
    ], 'fatura.csv', 'csv');
    $this->credit = Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Income)->sole();

    $this->line = fn (string $description): Transaction => Transaction::query()
        ->where('account_id', $this->checking->id)
        ->where('description', $description)
        ->sole();
});

it('shows the join on the line that names the card, not on the first of the file', function () {
    $key = StatementImporter::keys([
        new StatementLine(CarbonImmutable::parse('2026-12-09'), Money::parse('-700,00'), 'FATURA LUZ'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAG FATURA CARTAO AZUL'),
    ])[1];

    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->checking->id)
        ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n09/12/2026;FATURA LUZ;-700,00\n10/12/2026;PAG FATURA CARTAO AZUL;-700,00"))
        ->call('analyze')
        ->assertHasNoErrors()
        ->assertSet('join', [$key])
        ->call('confirm')
        ->assertSet('notice', '2 lançamentos importados em Corrente (1 como pagamento de fatura, transferido para o cartão).');

    $payment = ($this->line)('PAG FATURA CARTAO AZUL');
    $power = ($this->line)('FATURA LUZ');

    expect($payment->type)->toBe(TransactionType::Transfer)
        ->and($this->credit->fresh()->transfer_id)->toBe($payment->transfer_id)
        ->and($power->type)->toBe(TransactionType::Expense)
        ->and($power->transfer_id)->toBeNull()
        ->and($power->category_id)->toBe($this->bills->id);
});

it('keeps the rows of the preview in the order of the file', function () {
    $rows = app(StatementImporter::class)->preview($this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-09'), Money::parse('-700,00'), 'FATURA LUZ'),
        new StatementLine(CarbonImmutable::parse('2026-12-12'), Money::parse('-80,00'), 'Mercado'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAG FATURA CARTAO AZUL'),
    ]);

    expect(array_map(fn ($row): string => $row->line->description, $rows))->toBe(['FATURA LUZ', 'Mercado', 'PAG FATURA CARTAO AZUL'])
        ->and($rows[0]->payment)->toBeNull()
        ->and($rows[0]->joins)->toBeNull()
        ->and($rows[0]->categoryId)->toBe($this->bills->id)
        ->and($rows[2]->payment?->cardId)->toBe($this->card->id)
        ->and($rows[2]->joins?->id)->toBe($this->credit->id);
});

it('asks about the line that names the card after a sync', function () {
    $provider = new class extends FakeAggregator
    {
        /** @var list<StatementLine> */
        public array $lines = [];

        public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
        {
            return $this->lines;
        }
    };
    $provider->lines = [
        new StatementLine(CarbonImmutable::parse('2026-12-09'), Money::parse('-700,00'), 'FATURA LUZ', 'b-1'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAG FATURA CARTAO AZUL', 'b-2'),
    ];
    app()->instance(FakeAggregator::class, $provider);

    $connection = BankConnection::factory()->for($this->user)->create();
    $link = new BankAccountLink(['external_account_id' => 'bank', 'name' => 'Conta corrente', 'mask' => '•••• 0001']);
    $link->connection()->associate($connection);
    $link->account()->associate($this->checking);
    $link->save();

    expect(app(BankSync::class)->sync($connection))->toBe(2);

    $pending = PendingCardJoin::query()->sole();

    expect($pending->credit_id)->toBe($this->credit->id)
        ->and($pending->expense_id)->toBe(($this->line)('PAG FATURA CARTAO AZUL')->id);
});

it('pays the open invoice with the line that names the card when the card has not seen it paid', function () {
    $this->credit->delete();

    app(StatementImporter::class)->import($this->user, $this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-09'), Money::parse('-700,00'), 'FATURA LUZ'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAG FATURA CARTAO AZUL'),
    ], 'extrato.csv', 'csv');

    $payment = ($this->line)('PAG FATURA CARTAO AZUL');
    $leg = Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Transfer)->sole();

    expect($payment->type)->toBe(TransactionType::Transfer)
        ->and($leg->transfer_id)->toBe($payment->transfer_id)
        ->and(($this->line)('FATURA LUZ')->type)->toBe(TransactionType::Expense);
});

it('takes the last digits of the card in its name as naming it', function () {
    $this->card->forceFill(['name' => 'Azul final 4321'])->save();

    $rows = app(StatementImporter::class)->preview($this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-11'), Money::parse('-700,00'), 'PAGTO CARTAO'),
        new StatementLine(CarbonImmutable::parse('2026-12-08'), Money::parse('-700,00'), 'PAGAMENTO FATURA 4321'),
    ]);

    expect($rows[0]->joins)->toBeNull()
        ->and($rows[1]->joins?->id)->toBe($this->credit->id);
});

it('without a name, joins the line dated closest to the payment of the card', function () {
    $rows = app(StatementImporter::class)->preview($this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-08'), Money::parse('-700,00'), 'FATURA MENSAL'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'DEB AUTOMATICO FATURA'),
    ]);

    expect($rows[0]->joins)->toBeNull()
        ->and($rows[0]->payment)->toBeNull()
        ->and($rows[1]->joins?->id)->toBe($this->credit->id);

    // The same lines the other way round in the file: still the closest.
    $rows = app(StatementImporter::class)->preview($this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'DEB AUTOMATICO FATURA'),
        new StatementLine(CarbonImmutable::parse('2026-12-08'), Money::parse('-700,00'), 'FATURA MENSAL'),
    ]);

    expect($rows[0]->joins?->id)->toBe($this->credit->id)
        ->and($rows[1]->joins)->toBeNull();
});

it('does not let a smaller line that names the card eat what the invoice owes before the one paying all of it', function () {
    $this->credit->delete();
    app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse('800,00'),
        occurredOn: CarbonImmutable::parse('2026-11-21'),
        description: 'Outra loja',
        accountId: $this->card->id,
    ));

    app(StatementImporter::class)->import($this->user, $this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-05'), Money::parse('-1500,00'), 'PAGTO FATURA CARTAO'),
        new StatementLine(CarbonImmutable::parse('2026-12-15'), Money::parse('-300,00'), 'PAG CARTAO AZUL'),
    ], 'extrato.csv', 'csv');

    expect(($this->line)('PAGTO FATURA CARTAO')->type)->toBe(TransactionType::Transfer)
        ->and(($this->line)('PAG CARTAO AZUL')->type)->toBe(TransactionType::Expense);
});

it('leaves a line of the bank account that was already imported out of the turns', function () {
    app(StatementImporter::class)->import($this->user, $this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAG FATURA CARTAO AZUL', 'f-1'),
    ], 'extrato.csv', 'csv');

    $rows = app(StatementImporter::class)->preview($this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-09'), Money::parse('-700,00'), 'FATURA LUZ', 'f-2'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAG FATURA CARTAO AZUL', 'f-1'),
    ]);

    expect($rows[1]->duplicate)->toBeTrue()
        ->and($rows[0]->payment)->toBeNull()
        ->and($rows[0]->joins)->toBeNull()
        ->and($rows[0]->categoryId)->toBe($this->bills->id);
});
