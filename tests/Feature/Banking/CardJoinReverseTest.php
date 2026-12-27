<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Dashboard\DashboardReport;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Banking\BankConnections;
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
| The other way round: the card came first, with the payment of its invoice, and now the
| statement of the bank account brings "PAGTO FATURA". The two used to become one transfer
| without a word, the payment of the card losing what it was. A sync now asks on the
| connections page, and an uploaded statement shows it ticked for the person to confirm.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    $this->bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas', 'kind' => CategoryKind::Expense]);
    CategorizationRule::factory()->for($this->user)->for($this->bills)->create(['contains' => 'fatura']);

    // On the invoice of December, closed on 03/12, and paid: the card's statement says so.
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

    $this->provider = new class extends FakeAggregator
    {
        /** @var array<string, list<StatementLine>> */
        public array $lines = [];

        public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
        {
            return $this->lines[$externalAccountId] ?? [];
        }
    };
    $this->provider->lines['bank'] = [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAGTO FATURA CARTAO AZUL', 'b-1'),
        new StatementLine(CarbonImmutable::parse('2026-12-12'), Money::parse('-80,00'), 'Mercado', 'b-2'),
    ];
    app()->instance(FakeAggregator::class, $this->provider);

    $this->connection = BankConnection::factory()->for($this->user)->create();
    $link = new BankAccountLink(['external_account_id' => 'bank', 'name' => 'Conta corrente', 'mask' => '•••• 0001']);
    $link->connection()->associate($this->connection);
    $link->account()->associate($this->checking);
    $link->save();

    $this->bankPayment = fn (): Transaction => Transaction::query()->where('account_id', $this->checking->id)->where('amount', -70000)->sole();
});

it('writes the line of the bank account as the expense it says and asks on the connections page', function () {
    expect(app(BankSync::class)->sync($this->connection))->toBe(2);

    $expense = ($this->bankPayment)();
    $pending = PendingCardJoin::query()->sole();

    expect($expense->type)->toBe(TransactionType::Expense)
        ->and($expense->category_id)->toBe($this->bills->id)
        ->and($this->credit->fresh()->type)->toBe(TransactionType::Income)
        ->and($this->credit->fresh()->transfer_id)->toBeNull()
        ->and([$pending->bank_connection_id, $pending->credit_id, $pending->expense_id])->toBe([$this->connection->id, $this->credit->id, $expense->id]);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('1 pagamento de fatura para confirmar')
        ->assertSee('Despesa “PAGTO FATURA CARTAO AZUL” de Corrente em 10/12/2026, em Contas fixas')
        ->assertSee('pagos em Cartão Azul em 11/12/2026');

    // The same days again: nothing new to ask.
    expect(app(BankSync::class)->sync($this->connection))->toBe(0)
        ->and(PendingCardJoin::query()->count())->toBe(1);
});

it('joins them when the person confirms, and the undo gives the category of the rule back', function () {
    app(BankSync::class)->sync($this->connection);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('joinCardPayment', PendingCardJoin::query()->sole()->id)
        ->assertSet('problem', null)
        ->assertDontSee('pagamento de fatura para confirmar');

    $expense = ($this->bankPayment)();
    $credit = $this->credit->fresh();

    expect($expense->type)->toBe(TransactionType::Transfer)
        ->and($credit->type)->toBe(TransactionType::Transfer)
        ->and($expense->transfer_id)->not->toBeNull()->toBe($credit->transfer_id)
        ->and($expense->category_before_join_id)->toBe($this->bills->id)
        ->and(app(DashboardReport::class)->for($this->user)->expenses->cents)->toBe(8000);

    $back = app(Ledger::class)->unmarkCardPayment($expense);

    expect($back->fresh()->type)->toBe(TransactionType::Expense)
        ->and($back->fresh()->category_id)->toBe($this->bills->id)
        ->and($this->credit->fresh()->type)->toBe(TransactionType::Income);

    app(BankSync::class)->sync($this->connection);
    expect(PendingCardJoin::query()->count())->toBe(0);
});

it('keeps both as they came when the person says they are apart', function () {
    app(BankSync::class)->sync($this->connection);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('keepCardPaymentApart', PendingCardJoin::query()->sole()->id)
        ->assertSet('notice', 'Ficaram separados: a despesa continua em Corrente e o pagamento em Cartão Azul. Se mudar de ideia, abra a despesa e escolha "É pagamento de fatura".');

    expect(($this->bankPayment)()->type)->toBe(TransactionType::Expense)
        ->and($this->credit->fresh()->type)->toBe(TransactionType::Income);
});

it('still pays an invoice the card has not seen paid without asking', function () {
    $this->credit->delete();

    app(BankSync::class)->sync($this->connection);

    $payment = ($this->bankPayment)();
    $leg = Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Transfer)->sole();

    expect($payment->type)->toBe(TransactionType::Transfer)
        ->and($leg->transfer_id)->toBe($payment->transfer_id)
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('shows the join ticked when the statement of the bank account is uploaded', function () {
    $key = StatementImporter::keys([new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAGTO FATURA CARTAO AZUL')])[0];

    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->checking->id)
        ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n10/12/2026;PAGTO FATURA CARTAO AZUL;-700,00\n12/12/2026;Mercado;-80,00"))
        ->call('analyze')
        ->assertHasNoErrors()
        ->assertSee('Juntar com o pagamento já no extrato de Cartão Azul')
        ->assertSee('juntam com o pagamento que já veio no extrato do cartão')
        ->assertSet('join', [$key])
        ->assertSeeHtml('data-payments-count>1 é pagamento de fatura')
        ->call('confirm')
        ->assertSet('notice', '2 lançamentos importados em Corrente (1 como pagamento de fatura, transferido para o cartão).');

    $payment = ($this->bankPayment)();

    expect($payment->type)->toBe(TransactionType::Transfer)
        ->and($this->credit->fresh()->transfer_id)->toBe($payment->transfer_id)
        ->and($payment->category_before_join_id)->toBe($this->bills->id)
        ->and(Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Transfer)->count())->toBe(1);

    // Taken back in Lançamentos: an expense of the bank, with the category its rule gives.
    $back = app(Ledger::class)->unmarkCardPayment($payment);

    expect($back->fresh()->category_id)->toBe($this->bills->id)
        ->and($this->credit->fresh()->type)->toBe(TransactionType::Income);
});

it('imports the line as an expense, with its category, when the person unticks it', function () {
    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->checking->id)
        ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n10/12/2026;PAGTO FATURA CARTAO AZUL;-700,00"))
        ->call('analyze')
        ->set('join', [])
        ->assertDontSeeHtml('data-payments-count')
        ->call('confirm')
        ->assertSet('notice', '1 lançamento importado em Corrente.');

    $expense = ($this->bankPayment)();

    expect($expense->type)->toBe(TransactionType::Expense)
        ->and($expense->category_id)->toBe($this->bills->id)
        ->and($this->credit->fresh()->type)->toBe(TransactionType::Income)
        ->and(Transaction::query()->where('type', TransactionType::Transfer)->exists())->toBeFalse()
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('joins only the payment of the card that was shown', function () {
    $preview = Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->checking->id)
        ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n10/12/2026;PAGTO FATURA CARTAO AZUL;-700,00"))
        ->call('analyze')
        ->assertSet('joinIds', fn (array $ids): bool => array_values($ids) === [$this->credit->id]);

    // Deleted in another tab before the confirmation: nothing of the card to join any more.
    $this->credit->delete();
    $preview->call('confirm');

    $payment = ($this->bankPayment)();
    $leg = Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Transfer)->sole();

    expect($payment->type)->toBe(TransactionType::Transfer)->and($leg->transfer_id)->toBe($payment->transfer_id);
});

it('joins a payment the person typed in on the card', function () {
    $this->credit->delete();
    $typed = app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Income,
        amount: Money::parse('700,00'),
        occurredOn: CarbonImmutable::parse('2026-12-11'),
        description: 'Pagamento da fatura',
        accountId: $this->card->id,
    ));
    expect($typed->fresh()->invoice_payment)->toBeTrue()->and($typed->import_key)->toBeNull();

    app(BankSync::class)->sync($this->connection);
    expect(PendingCardJoin::query()->sole()->credit_id)->toBe($typed->id);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('joinCardPayment', PendingCardJoin::query()->sole()->id)
        ->assertSet('problem', null);

    expect($typed->fresh()->transfer_id)->not->toBeNull()->toBe(($this->bankPayment)()->transfer_id);

    // Taken back, the payment typed in stays on the card as it was.
    app(Ledger::class)->unmarkCardPayment(($this->bankPayment)());
    expect($typed->fresh()->type)->toBe(TransactionType::Income);
});

it('asks once for each payment when two of the same amount come in', function () {
    app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse('700,00'),
        occurredOn: CarbonImmutable::parse('2026-11-25'),
        description: 'Loja',
        accountId: $this->card->id,
    ));
    app(StatementImporter::class)->import($this->user, $this->card, [
        new StatementLine(CarbonImmutable::parse('2026-12-13'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO', 'c-9'),
    ], 'fatura.csv', 'csv');
    $this->provider->lines['bank'] = [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAGTO FATURA CARTAO AZUL', 'b-1'),
        new StatementLine(CarbonImmutable::parse('2026-12-13'), Money::parse('-700,00'), 'PAGTO FATURA CARTAO AZUL', 'b-3'),
    ];

    app(BankSync::class)->sync($this->connection);

    $pairs = PendingCardJoin::query()->orderBy('id')->get();

    expect($pairs)->toHaveCount(2)
        ->and($pairs->pluck('credit_id')->unique())->toHaveCount(2)
        ->and($pairs->pluck('expense_id')->unique())->toHaveCount(2)
        ->and(Transaction::query()->where('type', TransactionType::Transfer)->exists())->toBeFalse();
});

it('never matches the payment of a card of someone else', function () {
    $stranger = User::factory()->create();
    $theirs = Account::factory()->for($stranger)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    app(StatementImporter::class)->import($stranger, $theirs, [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO'),
    ], 'fatura.csv', 'csv');
    $this->credit->delete();

    app(BankSync::class)->sync($this->connection);

    expect(PendingCardJoin::query()->count())->toBe(0)
        ->and(Transaction::query()->where('account_id', $theirs->id)->sole()->type)->toBe(TransactionType::Income)
        ->and(Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Transfer)->sole()->transfer_id)->toBe(($this->bankPayment)()->transfer_id);
});
