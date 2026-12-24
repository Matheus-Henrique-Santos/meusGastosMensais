<?php

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Dashboard\DashboardReport;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\InvoiceStatus;
use App\Finance\InvoiceSummary;
use App\Finance\Ledger;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Imports\ImportStatement;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\CategorizationRule;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
| The same money must not count twice: as purchases on the card and as "PAGTO FATURA" in the
| statement of the bank account. Every path ends in one transfer, whatever came first.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Roxo']);
    $this->importer = app(StatementImporter::class);

    // On the invoice of December, closed on 03/12.
    chargeCard($this->card, '1.500,00', '2026-11-20');
});

function chargeCard(Account $card, string $amount, string $date): void
{
    app(Ledger::class)->save($card->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse($amount),
        occurredOn: CarbonImmutable::parse($date),
        description: 'Compra',
        accountId: $card->id,
    ));
}

/**
 * @param  list<array{0: string, 1: string, 2: string}>  $lines  date, amount, description
 */
function importLines(Account $account, array $lines): int
{
    return app(StatementImporter::class)->import(
        $account->user,
        $account,
        array_map(fn (array $line) => new StatementLine(CarbonImmutable::parse($line[0]), Money::parse($line[1]), $line[2]), $lines),
        'extrato.csv',
        'csv',
    )->imported_count;
}

/** Status of the card's invoices that have something on them, by month. */
function invoiceStatuses(Account $card): array
{
    return collect(InvoiceSummary::forCard($card))
        ->reject(fn (InvoiceSummary $summary) => $summary->total->isZero() && $summary->paid->isZero())
        ->mapWithKeys(fn (InvoiceSummary $summary) => [$summary->invoice->reference_month->format('Y-m') => $summary->status()])
        ->all();
}

function expectOneTransfer(Account $from, Account $card, int $cents): void
{
    $legs = Transaction::query()->where('type', TransactionType::Transfer)->orderBy('amount')->get();

    expect($legs->map(fn (Transaction $leg) => [$leg->account_id, $leg->amount->cents])->all())->toBe([[$from->id, -$cents], [$card->id, $cents]])
        ->and($legs[0]->transfer_id)->toBe($legs[1]->transfer_id)
        ->and(Transaction::query()->where('account_id', $card->id)->where('type', TransactionType::Income)->count())->toBe(0)
        ->and(app(DashboardReport::class)->for($from->user)->expenses->cents)->toBe(0);
}

it('writes the line that paid the invoice as a transfer to the card', function () {
    $imported = importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO'], ['2026-12-11', '-80,00', 'Mercado']]);

    expect($imported)->toBe(2)
        ->and(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Paid])
        ->and(app(DashboardReport::class)->for($this->user)->expenses->cents)->toBe(8000);

    // The same statement again, and the one of the card, bring nothing new.
    expect(importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO'], ['2026-12-11', '-80,00', 'Mercado']]))->toBe(0)
        ->and(importLines($this->card, [['2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO']]))->toBe(0);

    Transaction::query()->where('description', 'Mercado')->delete();
    expectOneTransfer($this->checking, $this->card, 150000);
});

it('joins the payment that came first in the statement of the card', function () {
    importLines($this->card, [['2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO']]);

    expect(importLines($this->checking, [['2026-12-10', '-1500,00', 'DEB AUT FATURA']]))->toBe(1)
        ->and(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Paid]);
    expectOneTransfer($this->checking, $this->card, 150000);
});

it('joins the expense of the bank account when the card is imported later', function () {
    // Nothing on this card yet, so nothing tells what the payment was.
    $other = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    importLines($this->checking, [['2026-12-10', '-700,00', 'PAGTO FATURA CARTAO AZUL']]);
    expect(Transaction::query()->where('account_id', $this->checking->id)->sole()->type)->toBe(TransactionType::Expense);

    importLines($other, [['2026-11-20', '-700,00', 'Loja'], ['2026-12-10', '700,00', 'PAGAMENTO RECEBIDO']]);

    expectOneTransfer($this->checking, $other, 70000);
    expect(invoiceStatuses($other))->toBe(['2026-12' => InvoiceStatus::Paid]);
});

it('recognises a payment already recorded by the person, on both sides', function () {
    $paid = app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Transfer,
        amount: Money::parse('1.500,00'),
        occurredOn: CarbonImmutable::parse('2026-12-09'),
        description: 'Paguei o cartão',
        accountId: $this->checking->id,
        toAccountId: $this->card->id,
    ));

    expect(importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO']]))->toBe(0)
        ->and(importLines($this->card, [['2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO']]))->toBe(0);
    expectOneTransfer($this->checking, $this->card, 150000);

    // Deleted, neither statement brings it back.
    app(Ledger::class)->delete($paid->fresh());

    expect(importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO']]))->toBe(0)
        ->and(importLines($this->card, [['2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO']]))->toBe(0)
        ->and(Transaction::query()->where('type', TransactionType::Transfer)->count())->toBe(0);
});

it('confirms a payment that was only scheduled', function (string $account, string $date, string $amount, string $description) {
    app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Transfer,
        amount: Money::parse('1.500,00'),
        occurredOn: CarbonImmutable::parse('2026-12-10'),
        description: 'Pagar o cartão',
        accountId: $this->checking->id,
        paid: false,
        toAccountId: $this->card->id,
    ));
    expect(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Overdue]);

    importLines($this->{$account}, [[$date, $amount, $description]]);

    expect(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Paid])
        ->and(Transaction::query()->where('type', TransactionType::Transfer)->where('paid', true)->count())->toBe(2);
})->with([
    'by the bank account' => ['checking', '2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO'],
    'by the card' => ['card', '2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO'],
]);

it('does not take a bill for part of the invoice because a word of it is in the name of the card', function (string $card, string $description) {
    $this->card->update(['name' => $card]);

    importLines($this->checking, [['2026-12-10', '-120,00', $description]]);

    expect(Transaction::query()->where('account_id', $this->checking->id)->sole()->type)->toBe(TransactionType::Expense);
})->with([
    ['Cartão Banco do Brasil', 'DEB AUTOMATICO TELEFONICA BRASIL'],
    ['Cartão Banco do Brasil', 'PAGTO FATURA CARTAO TIM BRASIL'],
    ['Cartão Mercado Pago', 'CARTAO DEBITO MERCADO SAO JOAO'],
    ['Cartão Itaú', 'DEB AUT ITAU CONSORCIO'],
    ['Cartão Itaú', 'DEB AUT ITAU PREVIDENCIA'],
    ['Cartão Itaú Black', 'PAGTO CARTAO ITAU'],
]);

/** Month of the invoice each payment of the card is on, by amount in cents. */
function paymentsByInvoice(Account $card): array
{
    return Transaction::query()->where('account_id', $card->id)->where('amount', '>', 0)->with('invoice')->orderBy('amount')->get()
        ->mapWithKeys(fn (Transaction $payment) => [$payment->amount->cents => $payment->invoice?->reference_month->format('Y-m')])->all();
}

function statusOn(Account $card, string $month): InvoiceStatus
{
    return collect(InvoiceSummary::forCard($card))
        ->sole(fn (InvoiceSummary $summary) => $summary->invoice->reference_month->format('Y-m') === $month)
        ->status();
}

it('puts each payment of the card statements on its invoice, whatever comes first', function (array $order) {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    // Each statement has the purchases of its month and the payment of the one before.
    $files = [
        'nov' => [['2026-10-20', '-400,00', 'Loja'], ['2026-10-10', '300,00', 'PAGAMENTO RECEBIDO']],
        'dez' => [['2026-11-20', '-500,00', 'Loja'], ['2026-11-10', '400,00', 'PAGAMENTO RECEBIDO']],
        'jan' => [['2026-12-05', '-50,00', 'Loja'], ['2026-12-10', '500,00', 'PAGAMENTO RECEBIDO']],
    ];

    foreach ($order as $month) {
        importLines($card, $files[$month]);
    }

    // The one of R$ 300,00 paid an invoice from before the first statement.
    expect(paymentsByInvoice($card))->toBe([30000 => '2026-11', 40000 => '2026-11', 50000 => '2026-12'])
        ->and(statusOn($card, '2026-11'))->toBe(InvoiceStatus::Paid)
        ->and(statusOn($card, '2026-12'))->toBe(InvoiceStatus::Paid);
})->with([
    'oldest first' => [['nov', 'dez', 'jan']],
    'newest first' => [['jan', 'dez', 'nov']],
    'the one in the middle last' => [['jan', 'nov', 'dez']],
    'the one in the middle first' => [['dez', 'jan', 'nov']],
]);

it('prefers the invoice of the exact amount to an older one still owing', function () {
    chargeCard($this->card, '400,00', '2026-10-20');

    importLines($this->card, [['2026-12-10', '1500,00', 'PAGAMENTO RECEBIDO']]);

    expect(paymentsByInvoice($this->card))->toBe([150000 => '2026-12'])
        ->and(statusOn($this->card, '2026-11'))->toBe(InvoiceStatus::Overdue)
        ->and(statusOn($this->card, '2026-12'))->toBe(InvoiceStatus::Paid);
});

it('takes part of an invoice to the month before when its purchases arrive later', function () {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    importLines($card, [['2026-11-10', '450,00', 'PAGAMENTO RECEBIDO'], ['2026-11-20', '-80,00', 'Loja']]);
    importLines($card, [['2026-10-20', '-500,00', 'Loja']]);

    $november = InvoiceSummary::forCard($card)[0];

    expect(paymentsByInvoice($card))->toBe([45000 => '2026-11'])
        ->and($november->remaining()->cents)->toBe(5000);
});

it('does not touch a payment typed in by the person when a statement arrives', function () {
    $ahead = app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Transfer,
        amount: Money::parse('400,00'),
        occurredOn: CarbonImmutable::parse('2026-11-10'),
        description: 'Adiantei',
        accountId: $this->checking->id,
        toAccountId: $this->card->id,
    ));

    importLines($this->card, [['2026-10-20', '-400,00', 'Loja']]);

    expect(Transaction::query()->where('transfer_id', $ahead->transfer_id)->where('account_id', $this->card->id)->sole()->invoice->reference_month->format('Y-m'))->toBe('2026-12');
});

it('lets the person say that an expense paid the card, and take it back', function () {
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PIX BANCO ROXO']]);
    $expense = Transaction::query()->where('account_id', $this->checking->id)->sole();
    expect($expense->type)->toBe(TransactionType::Expense);

    $list = Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('edit', $expense->id)
        ->assertSee('Pagou a fatura de um cartão?')
        ->call('markAsCardPayment')
        ->assertHasErrors('paidCardId')
        ->set('paidCardId', (string) $this->card->id)
        ->call('markAsCardPayment')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertSet('notice', 'PIX BANCO ROXO agora é pagamento de fatura e não conta mais como despesa.');

    expectOneTransfer($this->checking, $this->card, 150000);
    expect(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Paid]);

    // Neither statement writes it again.
    expect(importLines($this->checking, [['2026-12-10', '-1500,00', 'PIX BANCO ROXO']]))->toBe(0)
        ->and(importLines($this->card, [['2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO']]))->toBe(0);

    $list->call('edit', $expense->id)
        ->assertSee('Conta como pagamento da fatura de')
        ->call('unmarkCardPayment')
        ->assertSet('notice', 'PIX BANCO ROXO voltou a ser uma despesa. Escolha a categoria dela em Editar.');

    // The card confirmed the payment meanwhile: it keeps its own side.
    $credit = Transaction::query()->where('account_id', $this->card->id)->where('amount', '>', 0)->sole();
    expect($expense->fresh()->only('type', 'transfer_id'))->toBe(['type' => TransactionType::Expense, 'transfer_id' => null])
        ->and([$credit->type, $credit->transfer_id, $credit->invoice_payment])->toBe([TransactionType::Income, null, true])
        ->and(app(DashboardReport::class)->for($this->user)->expenses->cents)->toBe(150000);
});

it('keeps what was typed in the form when the card is chosen and Salvar is pressed, and when it is taken back', function () {
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PIX BANCO ROXO']]);
    $expense = Transaction::query()->where('account_id', $this->checking->id)->sole();

    $list = Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('edit', $expense->id)
        ->set('form.description', 'Fatura do Roxo')
        ->set('paidCardId', (string) $this->card->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertSet('notice', 'Fatura do Roxo agora é pagamento de fatura e não conta mais como despesa.');

    expectOneTransfer($this->checking, $this->card, 150000);
    expect($expense->fresh()->description)->toBe('Fatura do Roxo');

    $list->call('edit', $expense->id)
        ->set('form.description', 'Pix para o Roxo')
        ->call('unmarkCardPayment')
        ->assertSet('notice', 'Pix para o Roxo voltou a ser uma despesa. Escolha a categoria dela em Editar.');

    expect($expense->fresh()->only('type', 'description'))->toBe(['type' => TransactionType::Expense, 'description' => 'Pix para o Roxo']);
});

it('saves nothing when the expense cannot become the payment of the card', function () {
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PIX BANCO ROXO']]);
    $expense = Transaction::query()->where('account_id', $this->checking->id)->sole();

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('edit', $expense->id)
        ->set('form.description', 'Outro nome')
        ->set('paidCardId', (string) $this->checking->id)
        ->call('save')
        ->assertHasErrors('paidCardId')
        ->assertSet('showModal', true);

    // The edit and the marking are one change: the description waits for a valid card.
    expect($expense->fresh()->only('type', 'description'))->toBe(['type' => TransactionType::Expense, 'description' => 'PIX BANCO ROXO']);
});

it('joins an expense marked by hand with the payment already in the statement of the card', function () {
    importLines($this->card, [['2026-12-11', '1500,00', 'PAGAMENTO RECEBIDO']]);
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PIX BANCO ROXO']]);

    app(Ledger::class)->markAsCardPayment($this->user, Transaction::query()->where('account_id', $this->checking->id)->sole(), $this->card->id);

    expectOneTransfer($this->checking, $this->card, 150000);
    expect(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Paid]);
});

it('gives back a credit the person had typed on the card, and confirms what was only scheduled', function () {
    $type = fn (Account $account, TransactionType $type, string $description, bool $paid) => app(Ledger::class)->save($this->user, new Entry(
        type: $type,
        amount: Money::parse('1.500,00'),
        occurredOn: CarbonImmutable::parse('2026-12-10'),
        description: $description,
        accountId: $account->id,
        paid: $paid,
    ));
    $credit = $type($this->card, TransactionType::Income, 'Pagamento recebido', true);
    $expense = $type($this->checking, TransactionType::Expense, 'Pagar o cartão', false);
    $ledger = app(Ledger::class);

    $ledger->markAsCardPayment($this->user, $expense, $this->card->id);

    expectOneTransfer($this->checking, $this->card, 150000);
    expect($expense->fresh()->paid)->toBeTrue();

    $ledger->unmarkCardPayment($expense->fresh());

    expect($credit->fresh()->only('type', 'transfer_id', 'invoice_payment'))->toBe(['type' => TransactionType::Income, 'transfer_id' => null, 'invoice_payment' => true]);
});

it('leaves an imported payment on the invoice the person chose for it', function () {
    importLines($this->card, [['2026-12-10', '1500,00', 'PAGAMENTO RECEBIDO'], ['2026-12-05', '-50,00', 'Loja']]);
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO']]);
    $leg = Transaction::query()->where('account_id', $this->checking->id)->sole();
    $january = collect(InvoiceSummary::forCard($this->card))->last()->invoice;

    app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Transfer,
        amount: Money::parse('1.500,00'),
        occurredOn: CarbonImmutable::parse('2026-12-10'),
        description: 'PAGTO FATURA CARTAO',
        accountId: $this->checking->id,
        toAccountId: $this->card->id,
        invoiceId: $january->id,
    ), $leg);
    importLines($this->card, [['2026-12-06', '-10,00', 'Padaria']]);

    expect(paymentsByInvoice($this->card))->toBe([150000 => '2027-01']);
});

it('takes back what the import took for a payment, leaving nothing on the card', function () {
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO']]);
    $ledger = app(Ledger::class);

    $expense = $ledger->unmarkCardPayment(Transaction::query()->where('account_id', $this->checking->id)->sole());

    expect($expense->fresh()->type)->toBe(TransactionType::Expense)
        ->and(Transaction::query()->where('account_id', $this->card->id)->where('amount', '>', 0)->exists())->toBeFalse()
        ->and(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Overdue])
        ->and(fn () => $ledger->unmarkCardPayment($expense->fresh()))->toThrow(InvalidEntry::class);
});

it('only marks a whole expense of a bank account, on a card of the same person', function () {
    $ledger = app(Ledger::class);
    $purchase = Transaction::query()->where('account_id', $this->card->id)->sole();
    importLines($this->checking, [['2026-12-10', '-1500,00', 'PIX BANCO ROXO'], ['2026-12-11', '10,00', 'Rendimento']]);
    $expense = Transaction::query()->where('amount', -150000)->where('account_id', $this->checking->id)->sole();
    $income = Transaction::query()->where('amount', 1000)->sole();
    $stranger = Account::factory()->creditCard()->create();

    expect(fn () => $ledger->markAsCardPayment($this->user, $purchase, $this->card->id))->toThrow(InvalidEntry::class)
        ->and(fn () => $ledger->markAsCardPayment($this->user, $income, $this->card->id))->toThrow(InvalidEntry::class)
        ->and(fn () => $ledger->markAsCardPayment($this->user, $expense, $this->checking->id))->toThrow(InvalidEntry::class)
        ->and(fn () => $ledger->markAsCardPayment($this->user, $expense, $stranger->id))->toThrow(InvalidEntry::class);

    Livewire::actingAs(User::factory()->create())->test(TransactionList::class)->call('edit', $expense->id)->assertNotFound();
    expect($expense->fresh()->type)->toBe(TransactionType::Expense);
});

it('keeps as an expense what no card confirms', function (string $date, string $amount, string $description) {
    importLines($this->checking, [[$date, $amount, $description]]);

    expect(Transaction::query()->where('account_id', $this->checking->id)->sole()->type)->toBe(TransactionType::Expense)
        ->and(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Overdue]);
})->with([
    'a phone bill' => ['2026-12-10', '-120,00', 'PAGTO FATURA TELEFONE'],
    'more than the card owes' => ['2026-12-10', '-1800,00', 'PAGTO FATURA CARTAO ROXO'],
    'part of it, without naming the card' => ['2026-12-10', '-500,00', 'PAGTO FATURA CARTAO'],
    'before the invoice closed' => ['2026-12-01', '-1500,00', 'PAGTO FATURA CARTAO'],
    'the same amount in a debit card purchase' => ['2026-12-10', '-1500,00', 'COMPRA CARTAO LOJA'],
    'the same amount in something else' => ['2026-12-10', '-1500,00', 'PIX JOAO'],
]);

it('accepts part of the invoice when the statement names the card', function () {
    importLines($this->checking, [['2026-12-10', '-500,00', 'PAGTO FATURA CARTAO ROXO']]);

    $summary = InvoiceSummary::forCard($this->card)[0];
    expect([$summary->paid->cents, $summary->remaining()->cents])->toBe([50000, 100000]);
});

it('does not guess between two cards that owe the same, unless the statement names one', function () {
    $other = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    chargeCard($other, '1.500,00', '2026-11-20');

    importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO']]);
    expect(Transaction::query()->where('type', TransactionType::Transfer)->count())->toBe(0);

    importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA AZUL']]);
    expect(invoiceStatuses($other))->toBe(['2026-12' => InvoiceStatus::Paid])
        ->and(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Overdue]);
});

it('pays two invoices with two payments of the same statement', function () {
    chargeCard($this->card, '400,00', '2026-10-20');

    importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO'], ['2026-11-09', '-400,00', 'PAGTO FATURA CARTAO']]);

    expect(invoiceStatuses($this->card))->toBe(['2026-11' => InvoiceStatus::Paid, '2026-12' => InvoiceStatus::Paid]);
});

it('pays the right invoices when the statements come newest first', function () {
    chargeCard($this->card, '400,00', '2026-10-20');

    importLines($this->checking, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO']]);
    expect(invoiceStatuses($this->card))->toBe(['2026-11' => InvoiceStatus::Overdue, '2026-12' => InvoiceStatus::Paid]);

    importLines($this->checking, [['2026-11-09', '-400,00', 'PAGTO FATURA CARTAO']]);
    expect(invoiceStatuses($this->card))->toBe(['2026-11' => InvoiceStatus::Paid, '2026-12' => InvoiceStatus::Paid])
        ->and(Transaction::query()->where('account_id', $this->checking->id)->where('type', TransactionType::Expense)->count())->toBe(0);
});

it('pays invoices of the same amount each with its own payment, newest first', function (bool $oneFile) {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);
    chargeCard($card, '55,90', '2026-10-20');
    chargeCard($card, '55,90', '2026-11-20');
    $lines = [['2026-12-10', '-55,90', 'PAGTO FATURA CARTAO'], ['2026-11-09', '-55,90', 'PAGTO FATURA CARTAO']];

    foreach ($oneFile ? [$lines] : array_chunk($lines, 1) as $file) {
        importLines($this->checking, $file);
    }

    expect(invoiceStatuses($card))->toBe(['2026-11' => InvoiceStatus::Paid, '2026-12' => InvoiceStatus::Paid]);
})->with(['in one file' => true, 'in two files' => false]);

it('prefers the expense that speaks of a card to a bill of the same amount', function () {
    // Someone with a single card.
    $user = User::factory()->create();
    $checking = Account::factory()->for($user)->create();
    $card = Account::factory()->for($user)->creditCard()->create(['name' => 'Cartão Azul']);
    importLines($checking, [['2026-12-10', '-500,00', 'PAGTO CARTAO'], ['2026-12-11', '-500,00', 'DEB AUT ENERGIA']]);

    importLines($card, [['2026-12-11', '500,00', 'PAGAMENTO RECEBIDO']]);

    expect(Transaction::query()->where('account_id', $checking->id)->where('type', TransactionType::Expense)->sole()->description)->toBe('DEB AUT ENERGIA');
});

it('joins each card with the expense that names it', function () {
    $blue = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    $green = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Verde']);
    importLines($this->checking, [['2026-12-10', '-500,00', 'PAGTO FATURA CARTAO VERDE'], ['2026-12-10', '-500,00', 'PAGTO FATURA CARTAO AZUL']]);

    // Only the expense of the other card is left for this one: not its own.
    importLines($this->card, [['2026-12-10', '500,00', 'PAGAMENTO RECEBIDO']]);
    expect(Transaction::query()->where('type', TransactionType::Transfer)->count())->toBe(0);

    importLines($blue, [['2026-12-10', '500,00', 'PAGAMENTO RECEBIDO']]);
    importLines($green, [['2026-12-10', '500,00', 'PAGAMENTO RECEBIDO']]);

    $pairs = Transaction::query()->where('type', TransactionType::Transfer)->get()->groupBy('transfer_id')
        ->map(fn ($legs) => [$legs->firstWhere('account_id', $this->checking->id)->description, $legs->firstWhere('account_id', '!=', $this->checking->id)->account_id])
        ->values()->all();

    expect($pairs)->toEqualCanonicalizing([['PAGTO FATURA CARTAO AZUL', $blue->id], ['PAGTO FATURA CARTAO VERDE', $green->id]]);
});

it('never touches the cards of someone else', function () {
    $stranger = User::factory()->create();
    $account = Account::factory()->for($stranger)->create();

    importLines($account, [['2026-12-10', '-1500,00', 'PAGTO FATURA CARTAO ROXO']]);

    expect(Transaction::query()->where('account_id', $account->id)->sole()->type)->toBe(TransactionType::Expense)
        ->and(invoiceStatuses($this->card))->toBe(['2026-12' => InvoiceStatus::Overdue]);
});

it('shows in the preview what will become of each payment, rules included', function () {
    $bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas']);
    CategorizationRule::factory()->for($this->user)->for($bills)->create(['contains' => 'fatura']);

    $preview = fn () => Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->checking->id)
        ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n10/12/2026;PAGTO FATURA CARTAO;-1500,00\n11/12/2026;Fatura telefone;-120,00"))
        ->call('analyze')
        ->assertHasNoErrors();

    $preview()
        ->assertSee('Fatura de Cartão Roxo')
        ->assertSee('Pagamento de fatura entra como transferência para o cartão')
        ->assertSee('Contas fixas')
        ->assertSeeHtml('data-payments-count>1 é pagamento de fatura e entra como transferência.<')
        ->call('confirm')
        ->assertSet('notice', '2 lançamentos importados em Corrente (1 como pagamento de fatura, transferido para o cartão).');

    expect(ImportBatch::query()->latest('id')->first()->payments_count)->toBe(1);

    Livewire::test(TransactionList::class)
        ->assertViewHas('summary', fn ($summary) => $summary->expenses->cents === -12000);

    Transaction::query()->where('type', TransactionType::Transfer)->update(['import_key' => null]);
    $preview()->assertSee('Já lançado')->assertSee('Já importado');
});

/*
| The statement of the card, imported after the one of the bank account, used to turn the
| expense of the bank into a transfer without a word, and its category was lost.
*/
function previewCardStatement(User $user, Account $card, string $csv)
{
    return Livewire::actingAs($user)->test(ImportStatement::class)
        ->set('accountId', (string) $card->id)
        ->set('file', UploadedFile::fake()->createWithContent('cartao.csv', "Data;Histórico;Valor\n".$csv))
        ->call('analyze')
        ->assertHasNoErrors();
}

it('asks before a card statement takes an expense of the bank account along, ticked by default', function () {
    // Nothing on this card yet, so the bank statement keeps the payment as an expense.
    $other = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    $bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas']);
    CategorizationRule::factory()->for($this->user)->for($bills)->create(['contains' => 'fatura']);
    importLines($this->checking, [['2026-12-10', '-700,00', 'PAGTO FATURA CARTAO AZUL']]);
    $expense = Transaction::query()->where('account_id', $this->checking->id)->sole();
    expect($expense->type)->toBe(TransactionType::Expense)->and($expense->category_id)->toBe($bills->id);

    $key = StatementImporter::keys([new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO')])[0];

    previewCardStatement($this->user, $other, "20/11/2026;Loja;-700,00\n10/12/2026;PAGAMENTO RECEBIDO;700,00")
        ->assertSee('Juntar com a despesa de Corrente (Contas fixas)')
        ->assertSee('a categoria da despesa fica guardada para voltar se você desfizer')
        ->assertSet('join', [$key])
        ->assertSeeHtml('data-payments-count>1 é pagamento de fatura')
        ->call('confirm')
        ->assertSet('notice', '2 lançamentos importados em Cartão Azul (1 como pagamento de fatura, transferido para o cartão).');

    expectOneTransfer($this->checking, $other, 70000);
    expect($expense->fresh()->category_id)->toBeNull()
        ->and($expense->fresh()->category_before_join_id)->toBe($bills->id);

    // Taken back in Lançamentos, the expense is what it was, category included.
    $back = app(Ledger::class)->unmarkCardPayment($expense->fresh());

    expect($back->fresh()->type)->toBe(TransactionType::Expense)
        ->and($back->fresh()->category_id)->toBe($bills->id)
        ->and($back->fresh()->category_before_join_id)->toBeNull()
        ->and(Transaction::query()->where('account_id', $other->id)->where('amount', 70000)->sole()->type)->toBe(TransactionType::Income);
});

it('leaves both sides as they are when the person unticks the payment', function () {
    $other = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    $bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas']);
    importLines($this->checking, [['2026-12-10', '-700,00', 'PAGTO FATURA CARTAO AZUL']]);
    Transaction::query()->where('account_id', $this->checking->id)->update(['category_id' => $bills->id]);

    previewCardStatement($this->user, $other, '10/12/2026;PAGAMENTO RECEBIDO;700,00')
        ->assertSee('Juntar com a despesa de Corrente')
        ->set('join', [])
        ->assertDontSeeHtml('data-payments-count')
        ->call('confirm')
        ->assertSet('notice', '1 lançamento importado em Cartão Azul.');

    $expense = Transaction::query()->where('account_id', $this->checking->id)->sole();
    expect($expense->type)->toBe(TransactionType::Expense)
        ->and($expense->category_id)->toBe($bills->id)
        ->and(Transaction::query()->where('type', TransactionType::Transfer)->exists())->toBeFalse()
        ->and(Transaction::query()->where('account_id', $other->id)->sole()->type)->toBe(TransactionType::Income);
});

it('joins each confirmed payment with the expense the person saw for it', function () {
    $other = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    importLines($this->checking, [['2026-12-09', '-750,00', 'PAGTO FATURA CARTAO AZUL'], ['2026-12-10', '-750,00', 'PAGTO FATURA CARTAO AZUL']]);
    [$first, $second] = Transaction::query()->where('account_id', $this->checking->id)->orderBy('occurred_on')->get();
    $line = new StatementLine(CarbonImmutable::parse('2026-12-11'), Money::parse('750,00'), 'PAGAMENTO RECEBIDO');
    $keys = StatementImporter::keys([$line, $line]);

    // The closest date goes to the first payment, the other expense to the second.
    previewCardStatement($this->user, $other, "11/12/2026;PAGAMENTO RECEBIDO;750,00\n11/12/2026;PAGAMENTO RECEBIDO;750,00")
        ->assertSet('join', $keys)
        ->set('join', [$keys[1]])
        ->call('confirm');

    // Only the second stayed ticked: it takes the expense shown for it, not the one left free.
    expect($first->fresh()->type)->toBe(TransactionType::Transfer)
        ->and($second->fresh()->type)->toBe(TransactionType::Expense);
});

it('joins nothing but the expense that was shown, even if a better one arrived meanwhile', function () {
    $other = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    importLines($this->checking, [['2026-12-10', '-700,00', 'DEB AUT FATURA']]);
    $shown = Transaction::query()->where('account_id', $this->checking->id)->sole();

    $preview = previewCardStatement($this->user, $other, '10/12/2026;PAGAMENTO RECEBIDO;700,00')
        ->assertSet('joinIds', fn (array $ids): bool => array_values($ids) === [$shown->id]);

    // Another tab brings, before the confirmation, an expense that names the card.
    importLines($this->checking, [['2026-12-10', '-700,00', 'PAGTO FATURA CARTAO AZUL']]);
    $preview->call('confirm');

    expect(Transaction::query()->where('type', TransactionType::Transfer)->exists())->toBeFalse()
        ->and($shown->fresh()->type)->toBe(TransactionType::Expense);
});

it('does not give back a category that changed kind or is gone', function () {
    $other = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    $bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas']);
    importLines($this->checking, [['2026-12-10', '-700,00', 'PAGTO FATURA CARTAO AZUL']]);
    $expense = Transaction::query()->where('account_id', $this->checking->id)->sole();
    $expense->forceFill(['category_id' => $bills->id])->save();
    importLines($other, [['2026-11-20', '-700,00', 'Loja'], ['2026-12-10', '700,00', 'PAGAMENTO RECEBIDO']]);
    expect($expense->fresh()->category_before_join_id)->toBe($bills->id);

    $bills->forceFill(['kind' => CategoryKind::Income])->save();

    expect(app(Ledger::class)->unmarkCardPayment($expense->fresh())->fresh()->category_id)->toBeNull();
});

it('gives the category back when a payment marked by hand is taken back', function () {
    $bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas']);
    $expense = app(Ledger::class)->save($this->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse('-1.500,00'),
        occurredOn: CarbonImmutable::parse('2026-12-10'),
        description: 'Boleto',
        accountId: $this->checking->id,
        categoryId: $bills->id,
    ));

    $ledger = app(Ledger::class);
    $ledger->markAsCardPayment($this->user, $expense, $this->card->id);
    expect($expense->fresh()->category_id)->toBeNull();

    expect($ledger->unmarkCardPayment($expense->fresh())->fresh()->category_id)->toBe($bills->id);
});
