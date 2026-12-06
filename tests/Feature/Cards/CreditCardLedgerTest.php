<?php

use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\InvoiceStatus;
use App\Finance\InvoiceSummary;
use App\Finance\Ledger;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));

    $this->user = User::factory()->create();
    $this->card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10, limit: '5.000,00')->create(['name' => 'Cartão']);
    $this->checking = Account::factory()->for($this->user)->create(['opening_balance' => Money::parse('3.000,00')]);
    $this->category = Category::factory()->for($this->user)->create(['name' => 'Eletrônicos']);
    $this->ledger = app(Ledger::class);

    $this->buy = fn (string $amount, string $date, int $installments = 1, string $description = 'Fone') => $this->ledger->purchase($this->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse($amount),
        occurredOn: CarbonImmutable::parse($date),
        description: $description,
        accountId: $this->card->id,
        categoryId: $this->category->id,
    ), $installments);
});

/**
 * @param  list<Transaction>  $installments
 * @return list<array{string, int, string, string}>
 */
function installmentRows(array $installments): array
{
    return array_map(fn (Transaction $t) => [
        $t->description,
        $t->amount->cents,
        $t->occurred_on->toDateString(),
        $t->invoice->reference_month->toDateString(),
    ], $installments);
}

it('splits a purchase into instalments on consecutive invoices, extra cents on the first', function () {
    $rows = ($this->buy)('100,00', '2026-12-02', 3, 'Fone');

    expect(installmentRows($rows))->toBe([
        ['Fone (1/3)', -3334, '2026-12-02', '2026-12-01'],
        ['Fone (2/3)', -3333, '2027-01-02', '2027-01-01'],
        ['Fone (3/3)', -3333, '2027-02-02', '2027-02-01'],
    ])
        ->and(collect($rows)->pluck('installment_group')->unique())->toHaveCount(1)
        ->and(collect($rows)->every(fn (Transaction $t) => $t->paid && $t->category_id === $this->category->id))->toBeTrue();
});

it('sends a purchase made on the closing day to the next invoice', function () {
    [$onClosing] = ($this->buy)('50,00', '2026-12-03');
    [$before] = ($this->buy)('50,00', '2026-12-02');

    expect($onClosing->invoice->reference_month->toDateString())->toBe('2027-01-01')
        ->and($onClosing->invoice->closing_on->toDateString())->toBe('2027-01-03')
        ->and($onClosing->invoice->due_on->toDateString())->toBe('2027-01-10')
        ->and($before->invoice->reference_month->toDateString())->toBe('2026-12-01')
        ->and($onClosing->installment_group)->toBeNull();
});

it('counts the whole purchase against the limit at once and frees it with payments', function () {
    ($this->buy)('1.200,00', '2026-12-04', 12);

    $available = fn () => $this->card->fresh()->credit_limit->add(app(AccountBalances::class)->for($this->user)[$this->card->id]);

    expect($available()->format())->toBe('R$ 3.800,00');

    $invoice = $this->card->invoices()->orderBy('reference_month')->firstOrFail();
    $this->ledger->payInvoice($this->user, $invoice, new Entry(TransactionType::Transfer, Money::parse('100,00'), CarbonImmutable::parse('2027-01-10'), 'Pagamento fatura', $this->checking->id));

    expect($available()->format())->toBe('R$ 3.900,00')
        ->and(app(AccountBalances::class)->for($this->user)[$this->checking->id]->format())->toBe('R$ 2.900,00');
});

it('derives invoice totals, payments and status', function () {
    ($this->buy)('300,00', '2026-11-20', 3); // Dec, Jan, Feb invoices
    ($this->buy)('50,00', '2026-12-01');      // Dec invoice

    [$december, $january] = InvoiceSummary::forCard($this->card);

    expect($december->total->format())->toBe('R$ 150,00')
        ->and($december->status())->toBe(InvoiceStatus::Closed)
        ->and($january->status())->toBe(InvoiceStatus::Open);

    $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('100,00'), CarbonImmutable::today(), 'Pagamento parcial', $this->checking->id));
    [$december] = InvoiceSummary::forCard($this->card);

    expect([$december->paid->format(), $december->remaining()->format(), $december->status()])->toBe(['R$ 100,00', 'R$ 50,00', InvoiceStatus::Closed])
        ->and($december->status(CarbonImmutable::parse('2026-12-11')))->toBe(InvoiceStatus::Overdue);

    $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('50,00'), CarbonImmutable::today(), 'Pagamento final', $this->checking->id));
    [$december] = InvoiceSummary::forCard($this->card);

    expect($december->status(CarbonImmutable::parse('2026-12-11')))->toBe(InvoiceStatus::Paid);
});

it('refunds only the instalments not billed yet', function () {
    $rows = ($this->buy)('600,00', '2026-11-20', 6); // Dec (closed on the 3rd) … May

    expect($this->ledger->refundInstallments($rows[2])->cancelled)->toBe(5);

    expect(Transaction::query()->where('installment_group', $rows[0]->installment_group)->pluck('description')->all())->toBe(['Fone (1/6)']);
});

it('credits the billed instalments of a refunded purchase on the open invoice, to the cent, once', function () {
    // 100,01 in 5 → 20,01 + 4 × 20,00 on the Nov and Dec invoices (closed), then Jan, Feb, Mar.
    $rows = ($this->buy)('100,01', '2026-10-05', 5);

    $refund = $this->ledger->refundInstallments($rows[0]);

    expect($refund->cancelled)->toBe(3)
        ->and($refund->credited->cents)->toBe(2001 + 2000)
        ->and($refund->invoice?->reference_month->toDateString())->toBe('2027-01-01');

    $credit = Transaction::query()->whereNotNull('refund_of')->sole();
    expect([$credit->type, $credit->amount->cents, $credit->category_id, $credit->description, $credit->occurred_on->toDateString(), $credit->isInstallment()])
        ->toBe([TransactionType::Expense, 4001, $this->category->id, 'Estorno: Fone', '2026-12-05', false]);

    $again = $this->ledger->refundInstallments($rows[1]->fresh());
    expect($again->changedNothing())->toBeTrue()
        ->and(Transaction::query()->whereNotNull('refund_of')->count())->toBe(1);

    // Purchase plus credit nets to what is left on the card: nothing.
    expect(app(AccountBalances::class)->for($this->user)[$this->card->id]->cents)->toBe(0);
});

it('cancels without crediting when nothing of the purchase was billed', function () {
    $rows = ($this->buy)('90,00', '2026-12-04', 3);

    $refund = $this->ledger->refundInstallments($rows[0]);

    expect([$refund->cancelled, $refund->credited->cents, $refund->invoice])->toBe([3, 0, null])
        ->and(Transaction::query()->count())->toBe(0);
});

it('links a plain transfer into the card to the oldest invoice still owing, or the open one', function () {
    ($this->buy)('80,00', '2026-11-20'); // December, closed
    $transfer = fn (string $amount, ?int $invoiceId = null, ?int $to = null) => $this->ledger->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse($amount), CarbonImmutable::today(), 'Pagamento', $this->checking->id,
        toAccountId: $to ?? $this->card->id, invoiceId: $invoiceId,
    ));

    [, $in] = $this->ledger->legs($transfer('80,00'));
    expect($in->load('invoice')->invoice->reference_month->toDateString())->toBe('2026-12-01');

    [, $ahead] = $this->ledger->legs($transfer('5,00'));
    expect($ahead->load('invoice')->invoice->reference_month->toDateString())->toBe('2027-01-01');

    $other = Account::factory()->for($this->user)->creditCard(closingDay: 10, dueDay: 20, limit: '100,00')->create();
    $savings = Account::factory()->for($this->user)->create();

    expect(fn () => $transfer('1,00', $ahead->invoice_id, $other->id))->toThrow(InvalidEntry::class, 'fatura do cartão de destino')
        ->and(fn () => $transfer('1,00', $ahead->invoice_id, $savings->id))->toThrow(InvalidEntry::class, 'fatura do cartão de destino');
});

it('carries what a payment overpays into the next invoice instead of asking for it again', function () {
    ($this->buy)('100,00', '2026-11-20'); // December, closed
    ($this->buy)('300,00', '2026-12-04'); // January, open

    // One transfer covering both, with no invoice chosen: it lands on December, still owing.
    $this->ledger->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('400,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id,
        toAccountId: $this->card->id,
    ));

    [$december, $january] = InvoiceSummary::forCard($this->card);

    expect([$december->paid->format(), $december->remaining()->format(), $december->creditLeft()->format(), $december->status()])
        ->toBe(['R$ 400,00', 'R$ 0,00', 'R$ 300,00', InvoiceStatus::Paid])
        ->and([$january->carried->format(), $january->remaining()->format(), $january->creditLeft()->format()])
        ->toBe(['R$ 300,00', 'R$ 0,00', 'R$ 0,00'])
        ->and($january->status(CarbonImmutable::parse('2027-01-04')))->toBe(InvoiceStatus::Paid)
        ->and(app(AccountBalances::class)->for($this->user)[$this->card->id]->cents)->toBe(0);

    // The next payment is no longer pointed at January (nothing owed): it goes ahead to the open one.
    [, $in] = $this->ledger->legs($this->ledger->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('1,00'), CarbonImmutable::parse('2027-01-05'), 'Pagamento', $this->checking->id,
        toAccountId: $this->card->id,
    )));
    expect($in->load('invoice')->invoice->reference_month->toDateString())->toBe('2027-02-01');
});

it('carries a refund larger than the open invoice into the following invoices', function () {
    $rows = ($this->buy)('600,00', '2026-10-05', 6); // 100,00 on Nov and Dec (closed), Jan … Apr
    ($this->buy)('50,00', '2026-12-04', 2);           // 25,00 on Jan and Feb

    $refund = $this->ledger->refundInstallments($rows[0]);
    expect($refund->credited->format())->toBe('R$ 200,00');

    $byMonth = collect(InvoiceSummary::forCard($this->card))->keyBy(fn (InvoiceSummary $s) => $s->invoice->reference_month->format('Y-m'));

    expect([$byMonth['2027-01']->total->format(), $byMonth['2027-01']->remaining()->format(), $byMonth['2027-01']->creditLeft()->format()])
        ->toBe(['-R$ 175,00', 'R$ 0,00', 'R$ 175,00'])
        ->and([$byMonth['2027-02']->carried->format(), $byMonth['2027-02']->remaining()->format(), $byMonth['2027-02']->creditLeft()->format()])
        ->toBe(['R$ 175,00', 'R$ 0,00', 'R$ 150,00']);
});

it('keeps instalments from being edited or deleted one by one', function () {
    [$first] = ($this->buy)('100,00', '2026-12-04', 2);

    expect(fn () => $this->ledger->delete($first))->toThrow(InvalidEntry::class, 'estorne a compra')
        ->and(fn () => $this->ledger->save($this->user, new Entry(TransactionType::Expense, Money::parse('1,00'), CarbonImmutable::today(), 'x', $this->card->id), $first))
        ->toThrow(InvalidEntry::class);
});

it('rejects instalments outside a configured credit card or in impossible numbers', function () {
    $onChecking = fn () => $this->ledger->purchase($this->user, new Entry(TransactionType::Expense, Money::parse('10,00'), CarbonImmutable::today(), 'x', $this->checking->id), 2);

    expect($onChecking)->toThrow(InvalidEntry::class, 'cartão de crédito')
        ->and(fn () => ($this->buy)('10,00', '2026-12-04', 0))->toThrow(InvalidEntry::class, 'de 1 a 48 parcelas')
        ->and(fn () => ($this->buy)('0,02', '2026-12-04', 3))->toThrow(InvalidEntry::class, 'de 1 a 48 parcelas')
        ->and(Transaction::query()->count())->toBe(0);
});

it('puts single card entries and imported card lines on the right invoice, moving them when the date changes', function () {
    $entry = fn (string $date) => new Entry(TransactionType::Expense, Money::parse('20,00'), CarbonImmutable::parse($date), 'Padaria', $this->card->id);

    $transaction = $this->ledger->save($this->user, $entry('2026-12-02'));
    expect($transaction->invoice->reference_month->toDateString())->toBe('2026-12-01');

    $transaction = $this->ledger->save($this->user, $entry('2026-12-04'), $transaction);
    expect($transaction->fresh()->invoice->reference_month->toDateString())->toBe('2027-01-01');

    app(StatementImporter::class)->import($this->user, $this->card, [
        new StatementLine(CarbonImmutable::parse('2026-12-01'), Money::parse('-30,00'), 'Mercado'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-40,00'), 'Farmácia'),
    ], 'cartao.csv', 'csv');

    expect(Transaction::query()->whereIn('description', ['Mercado', 'Farmácia'])->orderBy('occurred_on')->with('invoice')->get()
        ->map(fn (Transaction $t) => $t->invoice?->reference_month->toDateString())->all())->toBe(['2026-12-01', '2027-01-01']);
});

it('only pays invoices of the user from another account', function () {
    [$purchase] = ($this->buy)('10,00', '2026-12-04');
    $invoice = $purchase->invoice;
    $pay = fn (User $user, int $from) => $this->ledger->payInvoice($user, $invoice, new Entry(TransactionType::Transfer, Money::parse('10,00'), CarbonImmutable::today(), 'x', $from));

    expect(fn () => $pay($this->user, $this->card->id))->toThrow(InvalidEntry::class, 'outra conta')
        ->and(fn () => $pay(User::factory()->create(), $this->checking->id))->toThrow(InvalidEntry::class);
});

it('stops counting an invoice payment once the transfer is edited to another account', function () {
    ($this->buy)('50,00', '2026-12-01');
    [$december] = InvoiceSummary::forCard($this->card);
    $savings = Account::factory()->for($this->user)->create(['name' => 'Poupança']);

    $payment = $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('50,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id));

    $this->ledger->save($this->user, new Entry(TransactionType::Transfer, Money::parse('50,00'), CarbonImmutable::today(), 'Guardar', $this->checking->id, toAccountId: $savings->id), $payment->fresh());

    [$december] = InvoiceSummary::forCard($this->card);

    expect($december->paid->format())->toBe('R$ 0,00')
        ->and(Transaction::query()->where('account_id', $savings->id)->sole()->invoice_id)->toBeNull();

    // Back to the card: money into a card always pays an invoice, here the one still owing.
    $this->ledger->save($this->user, new Entry(TransactionType::Transfer, Money::parse('50,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id, toAccountId: $this->card->id), $payment->fresh());

    expect(Transaction::query()->where('account_id', $this->card->id)->where('type', TransactionType::Transfer)->sole()->invoice_id)->toBe($december->invoice->id);
});

it('keeps the invoice when an invoice payment is edited on the same card', function () {
    ($this->buy)('50,00', '2026-12-01');
    [$december] = InvoiceSummary::forCard($this->card);

    $payment = $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('20,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id));

    $this->ledger->save($this->user, new Entry(TransactionType::Transfer, Money::parse('30,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id, toAccountId: $this->card->id), $payment->fresh());

    [$december] = InvoiceSummary::forCard($this->card);

    expect($december->paid->format())->toBe('R$ 30,00');
});

it('refuses a payment pointed at an invoice already paid, but keeps editing the one that paid it', function () {
    ($this->buy)('80,00', '2026-11-20'); // December, closed
    [$december] = InvoiceSummary::forCard($this->card);

    $payment = $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('80,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id));

    expect(fn () => $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('10,00'), CarbonImmutable::today(), 'De novo', $this->checking->id)))
        ->toThrow(InvalidEntry::class, 'já está paga');

    // The payment that settles it can still be renamed (and pay more: the excess is credit).
    $this->ledger->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('90,00'), CarbonImmutable::today(), 'Pagamento da fatura', $this->checking->id,
        toAccountId: $this->card->id, invoiceId: $december->invoice->id,
    ), $payment);

    [$december] = InvoiceSummary::forCard($this->card);
    expect($december->paid->format())->toBe('R$ 90,00')
        ->and($december->creditLeft()->format())->toBe('R$ 10,00')
        ->and(Transaction::query()->whereNotNull('transfer_id')->count())->toBe(2);
});

it('accepts paying more than a closed invoice owes and carries the excess', function () {
    ($this->buy)('80,00', '2026-11-20'); // December, closed
    ($this->buy)('30,00', '2026-12-04'); // January, open
    [$december] = InvoiceSummary::forCard($this->card);

    $this->ledger->payInvoice($this->user, $december->invoice, new Entry(TransactionType::Transfer, Money::parse('100,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id));

    [$december, $january] = InvoiceSummary::forCard($this->card);
    expect([$december->status(), $january->carried->format(), $january->remaining()->format()])
        ->toBe([InvoiceStatus::Paid, 'R$ 20,00', 'R$ 10,00']);
});
