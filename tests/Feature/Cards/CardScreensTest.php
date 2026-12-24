<?php

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\BudgetReport;
use App\Finance\Categorizer;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\InvoiceStatus;
use App\Finance\InvoiceSummary;
use App\Finance\Ledger;
use App\Livewire\Accounts\AccountManager;
use App\Livewire\Cards\CardInvoices;
use App\Livewire\Recurring\RecurringManager;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\Budget;
use App\Models\CategorizationRule;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));

    $this->user = User::factory()->create();
    $this->card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10, limit: '2.000,00')->create(['name' => 'Cartão Azul']);
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente', 'opening_balance' => Money::parse('1.000,00')]);
});

function cardPurchase(User $user, Account $card, string $amount, string $date, int $installments, string $description = 'Notebook'): array
{
    return app(Ledger::class)->purchase($user, new Entry(TransactionType::Expense, Money::parse($amount), CarbonImmutable::parse($date), $description, $card->id), $installments);
}

it('creates a credit card with closing day, due day and limit', function () {
    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('create')
        ->set('form.name', 'Cartão Verde')
        ->set('form.type', AccountType::CreditCard->value)
        ->call('save')
        ->assertHasErrors(['form.closingDay', 'form.dueDay', 'form.creditLimit'])
        ->set('form.closingDay', '25')
        ->set('form.dueDay', '5')
        ->set('form.creditLimit', '3.500,00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Limite disponível R$ 3.500,00 de R$ 3.500,00');

    $card = Account::query()->where('name', 'Cartão Verde')->sole();

    expect([$card->closing_day, $card->due_day, $card->credit_limit?->cents, $card->billingCycle()?->dueOn(CarbonImmutable::parse('2026-12-01'))->toDateString()])
        ->toBe([25, 5, 350000, '2027-01-05']);
});

it('clears the billing fields when an account stops being a card', function () {
    Livewire::actingAs($this->user)->test(AccountManager::class)
        ->call('edit', $this->card->id)
        ->assertSet('form.closingDay', '3')
        ->set('form.type', AccountType::Checking->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->card->fresh()->only('closing_day', 'due_day', 'credit_limit'))->toBe(['closing_day' => null, 'due_day' => null, 'credit_limit' => null]);
});

it('offers instalments only for new expenses on a configured card and creates them', function () {
    $component = Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.accountId', (string) $this->checking->id)
        ->assertViewHas('canSplit', false)
        ->set('form.accountId', (string) $this->card->id)
        ->assertViewHas('canSplit', true)
        ->assertSee('Parcelas')
        ->set('form.description', 'Geladeira')
        ->set('form.amount', '1.000,00')
        ->set('form.installments', '4')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Lançamento criado: Geladeira (1/4).');

    expect(Transaction::query()->orderBy('id')->pluck('amount')->map->cents->all())->toBe([-25000, -25000, -25000, -25000]);

    $component->set('form.installments', '49')->call('create')->set('form.installments', '49')
        ->set('form.accountId', (string) $this->card->id)->set('form.description', 'X')->set('form.amount', '10,00')
        ->call('save')
        ->assertHasErrors(['form.installments' => 'Escolha de 1 a 48 parcelas.']);
});

it('records a purchase in instalments once when the form is sent twice', function () {
    $component = Livewire::actingAs($this->user)->test(TransactionList::class)->call('create');
    $key = $component->get('form.submissionKey');

    $send = fn (string $submission) => $component
        ->set('form.type', 'expense')
        ->set('form.accountId', (string) $this->card->id)
        ->set('form.description', 'Geladeira')
        ->set('form.amount', '900,00')
        ->set('form.installments', '3')
        ->set('form.submissionKey', $submission)
        ->call('save')
        ->assertHasNoErrors();

    // Double click: the second request carries the same form (and key) as the first.
    $send($key);
    $send($key)->assertSet('notice', 'Lançamento criado: Geladeira (1/3).');

    expect(Transaction::query()->count())->toBe(3);

    // The same purchase made again on purpose is another one.
    $component->call('create');
    $send($component->get('form.submissionKey'));

    expect(Transaction::query()->count())->toBe(6);
});

it('refunds a purchase from the list instead of editing or deleting one instalment', function () {
    cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3); // Dec (closed), Jan, Feb

    Livewire::actingAs($this->user)->withQueryParams(['mes' => '2026-11'])->test(TransactionList::class)
        ->assertSee('Notebook (1/3)')
        ->assertSee('Estornar')
        ->call('delete', Transaction::query()->where('installment_number', 1)->value('id'))
        ->assertSet('notice', 'Compra estornada: 2 parcelas futuras canceladas; R$ 100,00 creditados na fatura de 01/2027.')
        ->call('refund', Transaction::query()->where('installment_number', 1)->value('id'))
        ->assertSet('problem', 'Esta compra já foi estornada.');

    expect(Transaction::query()->count())->toBe(2)
        ->and(Transaction::query()->whereNotNull('refund_of')->sole()->description)->toBe('Estorno: Notebook');
});

it('hides edit on a refund credit and refuses to change it', function () {
    [$first] = cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);
    app(Ledger::class)->refundInstallments($first);
    $credit = Transaction::query()->whereNotNull('refund_of')->sole();

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->assertSee('Estorno: Notebook')
        ->assertDontSee('aria-label="Editar Estorno: Notebook"', false);

    expect(fn () => app(Ledger::class)->save($this->user, new Entry(TransactionType::Expense, Money::parse('1,00'), CarbonImmutable::today(), 'x', $this->card->id), $credit))
        ->toThrow(InvalidEntry::class, 'estorno não é editado');
});

it('pays an invoice from the common transfer modal, linked to the invoice picked or the oldest one owing', function () {
    cardPurchase($this->user, $this->card, '150,00', '2026-11-20', 1); // December invoice, closed on the 3rd
    cardPurchase($this->user, $this->card, '40,00', '2026-12-04', 1);  // January invoice, open

    $component = Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.type', TransactionType::Transfer->value)
        ->set('form.accountId', (string) $this->checking->id)
        ->set('form.toAccountId', (string) $this->card->id)
        ->assertSee('Fatura paga')
        ->assertSee('12/2026 · Fechada · falta R$ 150,00')
        ->assertSee('01/2027 · Aberta · falta R$ 40,00')
        ->set('form.description', 'Pagamento cartão')
        ->set('form.amount', '150,00')
        ->call('save')
        ->assertHasNoErrors();

    $summaries = collect(InvoiceSummary::forCard($this->card))->keyBy(fn (InvoiceSummary $s) => $s->invoice->reference_month->format('Y-m'));
    expect($summaries['2026-12']->status())->toBe(InvoiceStatus::Paid)
        ->and($summaries['2027-01']->paid->cents)->toBe(0);

    $january = $summaries['2027-01']->invoice;
    $component->call('create')
        ->set('form.type', TransactionType::Transfer->value)
        ->set('form.accountId', (string) $this->checking->id)
        ->set('form.toAccountId', (string) $this->card->id)
        ->assertDontSee('12/2026 · Paga')
        ->set('form.invoiceId', (string) $january->id)
        ->set('form.description', 'Adiantamento')
        ->set('form.amount', '10,00')
        ->call('save')
        ->assertHasNoErrors();

    expect(collect(InvoiceSummary::forCard($this->card))->last()->paid->cents)->toBe(1000);
});

it('does not offer invoices for a transfer into an account that is not a card', function () {
    $savings = Account::factory()->for($this->user)->create(['name' => 'Poupança']);

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.type', TransactionType::Transfer->value)
        ->set('form.accountId', (string) $this->checking->id)
        ->set('form.toAccountId', (string) $savings->id)
        ->assertDontSee('Fatura paga');
});

it('shows the invoices of the card with totals, status and the limit', function () {
    cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);
    cardPurchase($this->user, $this->card, '50,00', '2026-12-04', 1, 'Livro');

    $this->actingAs($this->user)->get(route('cards.show', $this->card))
        ->assertOk()
        ->assertSee('Cartão Azul')
        ->assertSee('R$ 1.650,00') // available: 2.000 - 350
        ->assertSee('Fatura de janeiro de 2027')
        ->assertSee('Livro')
        ->assertSee('Notebook (2/3)');

    Livewire::actingAs($this->user)->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->assertSet('month', '2027-01')
        ->call('select', '2026-12')
        ->assertSee('Fatura de dezembro de 2026')
        ->assertSeeHtml('data-status>Fechada<')
        ->assertSeeHtml('data-remaining>R$ 100,00<');
});

it('pays an invoice from another account, in full or in part', function () {
    cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);

    $component = Livewire::actingAs($this->user)->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->call('select', '2026-12')
        ->call('openPayment')
        ->assertSet('payAmount', '100,00')
        ->set('payAmount', '40,00')
        ->call('pay')
        ->assertHasErrors(['payFrom'])
        ->set('payFrom', (string) $this->checking->id)
        ->call('pay')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Pagamento de R$ 40,00 registrado.')
        ->assertSeeHtml('data-remaining>R$ 60,00<');

    $component->call('openPayment')->set('payFrom', (string) $this->checking->id)->call('pay')
        ->assertSeeHtml('data-status>Paga<');

    expect((int) Transaction::query()->where('account_id', $this->checking->id)->sum('amount'))->toBe(-10000);
});

it('adds up a subscription only once its charge is confirmed, on the invoice and on the limit alike', function () {
    Livewire::actingAs($this->user)->test(RecurringManager::class)
        ->call('create')
        ->set('form.description', 'Streaming')
        ->set('form.amount', '55,00')
        ->set('form.accountId', (string) $this->card->id)
        ->set('form.startsOn', '2026-12-01')
        ->call('save')
        ->assertHasNoErrors();

    $charge = Transaction::query()->whereDate('occurred_on', '2026-12-01')->sole();

    $card = Livewire::test(CardInvoices::class, ['accountId' => $this->card->id])
        ->call('select', '2026-12')
        ->assertSeeHtml('data-total>R$ 0,00<')
        ->assertSee('Mais R$ 55,00 previstos')
        ->assertSeeHtml('data-available>R$ 2.000,00<')
        ->call('confirm', $charge->id)
        ->assertSet('notice', 'Cobrança confirmada: Streaming.')
        ->assertDispatched('focus-item', id: "invoice-item-{$charge->id}")
        ->assertSeeHtml('id="invoice-item-'.$charge->id.'" tabindex="-1"')
        ->assertDontSeeHtml('data-pending')
        ->assertSeeHtml('data-total>R$ 55,00<')
        ->assertSeeHtml('data-available>R$ 1.945,00<');

    $card->call('openPayment')->set('payFrom', (string) $this->checking->id)->call('pay')
        ->assertSeeHtml('data-status>Paga<')
        ->assertSeeHtml('data-available>R$ 2.000,00<');

    Livewire::actingAs(User::factory()->create())
        ->test(CardInvoices::class, ['accountId' => Account::factory()->for(auth()->user())->creditCard()->create()->id])
        ->call('confirm', $charge->id)
        ->assertNotFound();
});

it('does not take a pending transfer for a payment', function () {
    cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);

    app(Ledger::class)->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('100,00'), CarbonImmutable::parse('2026-12-10'), 'Agendado', $this->checking->id, paid: false, toAccountId: $this->card->id,
    ));

    Livewire::actingAs($this->user)->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->call('select', '2026-12')
        ->assertSeeHtml('data-status>Fechada<')
        ->assertSeeHtml('data-remaining>R$ 100,00<');
});

it('answers 404 for cards of someone else and for accounts that are not cards', function () {
    $foreign = Account::factory()->creditCard()->create();

    $this->actingAs($this->user)->get(route('cards.show', $foreign))->assertNotFound();
    $this->actingAs($this->user)->get(route('cards.show', $this->checking))->assertNotFound();
});

it('keeps a refund credit paid, out of rules and recorded as made by who refunded', function () {
    [$first] = cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);

    Livewire::actingAs($this->user)->test(TransactionList::class)->call('refund', $first->id);
    $credit = Transaction::query()->whereNotNull('refund_of')->sole();

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->assertDontSee(route('rules.index', ['lancamento' => $credit->id]), false)
        ->assertDontSee('wire:click="togglePaid('.$credit->id.')"', false)
        ->call('togglePaid', $credit->id)
        ->assertSet('problem', 'Um estorno já foi devolvido pelo cartão e não fica pendente.');

    expect($credit->fresh()->paid)->toBeTrue()
        ->and($credit->created_by)->toBe($this->user->id);

    // A rule matching its description never files the credit (it mirrors the purchase).
    CategorizationRule::factory()->create([
        'category_id' => Category::factory()->for($this->user)->create()->id,
        'contains' => 'estorno',
    ]);
    expect(Categorizer::for($this->user)->applyToUncategorized())->toBe(0)
        ->and($credit->fresh()->category_id)->toBeNull();
});

it('records the refund credit as made by the member who refunded', function () {
    [$first] = cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);
    $member = User::factory()->create();

    app(Ledger::class)->refundInstallments($first, $member);

    expect(Transaction::query()->whereNotNull('refund_of')->sole()->created_by)->toBe($member->id);
});

it('never shows a budget below nothing spent when a refund outweighs the month', function () {
    $category = Category::factory()->for($this->user)->create(['name' => 'Eletrônicos']);
    Budget::factory()->for($category)->create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => Money::parse('100,00')]);
    // 3 × 100,00 from 20/11: the 1st is billed on the December invoice (closed on the 3rd).
    [$first] = app(Ledger::class)->purchase($this->user, new Entry(TransactionType::Expense, Money::parse('300,00'), CarbonImmutable::parse('2026-11-20'), 'Notebook', $this->card->id, $category->id), 3);

    app(Ledger::class)->refundInstallments($first);

    $line = BudgetReport::for($this->user, CarbonImmutable::parse('2026-12-01'))->sole();
    expect($line->spent->cents)->toBe(0)
        ->and($line->percent())->toBe(0);
});

it('asks before crediting the billed instalments of a purchase from before refund credits', function () {
    config(['cards.refund_credit_since' => '2026-12-06T02:35:00-03:00']);
    [$first] = cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3); // created on 05/12: legacy
    [$other] = cardPurchase($this->user, $this->card, '90,00', '2026-11-20', 3, 'Cadeira');

    $list = Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('refund', $first->id)
        ->assertSet('legacyRefund', $first->id)
        ->assertSee('Já lancei: só cancelar as futuras');

    // Nothing happens until the person answers.
    expect(Transaction::query()->where('installment_group', $first->installment_group)->count())->toBe(3)
        ->and(Transaction::query()->whereNotNull('refund_of')->exists())->toBeFalse();

    $list->call('refund', $first->id, 'keep')->assertSet('legacyRefund', null);
    expect(Transaction::query()->where('installment_group', $first->installment_group)->count())->toBe(1)
        ->and(Transaction::query()->whereNotNull('refund_of')->exists())->toBeFalse();

    $list->call('refund', $other->id)->assertSet('legacyRefund', $other->id)
        ->call('refund', $other->id, 'credit')->assertSet('legacyRefund', null);
    expect(Transaction::query()->where('refund_of', $other->installment_group)->sole()->amount->cents)->toBe(3000);

    // Purchases recorded after the rule are refunded straight away.
    config(['cards.refund_credit_since' => '2026-12-01T00:00:00-03:00']);
    [$new] = cardPurchase($this->user, $this->card, '60,00', '2026-11-20', 2, 'Mesa');
    $list->call('refund', $new->id)->assertSet('legacyRefund', null);
    expect(Transaction::query()->where('refund_of', $new->installment_group)->exists())->toBeTrue();
});

it('keeps an old card payment without invoice unlinked when it is edited', function () {
    cardPurchase($this->user, $this->card, '150,00', '2026-11-20', 1); // December, closed and owing
    $payment = app(Ledger::class)->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('150,00'), CarbonImmutable::today(), 'Pagamento', $this->checking->id, toAccountId: $this->card->id,
    ));
    [, $in] = app(Ledger::class)->legs($payment);
    $in->forceFill(['invoice_id' => null])->save(); // as recorded before payments were linked to invoices

    app(Ledger::class)->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('150,00'), CarbonImmutable::today(), 'Pagamento antigo', $this->checking->id, toAccountId: $this->card->id,
    ), $payment);

    expect($in->fresh()->invoice_id)->toBeNull();

    [$december] = InvoiceSummary::forCard($this->card);
    app(Ledger::class)->save($this->user, new Entry(
        TransactionType::Transfer, Money::parse('150,00'), CarbonImmutable::today(), 'Pagamento antigo', $this->checking->id,
        toAccountId: $this->card->id, invoiceId: $december->invoice->id,
    ), $payment);

    expect($in->fresh()->invoice_id)->toBe($december->invoice->id);
});

it('records one invoice payment when the form is sent twice', function () {
    cardPurchase($this->user, $this->card, '300,00', '2026-11-20', 3);

    $component = Livewire::actingAs($this->user)->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->call('select', '2026-12')
        ->call('openPayment')
        ->set('payFrom', (string) $this->checking->id)
        ->set('payAmount', '40,00');
    $key = $component->get('payKey');

    // Double click: the second request carries the same form (and key) as the first.
    $component->call('pay')->assertHasNoErrors()
        ->set('payFrom', (string) $this->checking->id)->set('payAmount', '40,00')->set('payKey', $key)
        ->call('pay')->assertHasNoErrors();

    expect(Transaction::query()->whereNotNull('transfer_id')->count())->toBe(2);
    $component->assertSeeHtml('data-remaining>R$ 60,00<');

    // Opening the form again is a new payment.
    $component->call('openPayment')->set('payFrom', (string) $this->checking->id)->set('payAmount', '10,00')->call('pay');
    expect($component->get('payKey'))->not->toBe($key)
        ->and(Transaction::query()->whereNotNull('transfer_id')->count())->toBe(4);
});

it('records one transfer per submission key, and never for edits', function () {
    $entry = fn (string $description, ?string $key) => new Entry(
        TransactionType::Transfer, Money::parse('25,00'), CarbonImmutable::today(), $description, $this->checking->id,
        toAccountId: $this->card->id, submissionKey: $key,
    );

    $first = app(Ledger::class)->save($this->user, $entry('Pagamento', 'form-1'));
    $again = app(Ledger::class)->save($this->user, $entry('Pagamento', 'form-1'));
    $other = app(Ledger::class)->save($this->user, $entry('Pagamento', 'form-2'));

    expect($again->id)->toBe($first->id)
        ->and($other->id)->not->toBe($first->id)
        ->and(Transaction::query()->whereNotNull('transfer_id')->count())->toBe(4);

    // Another person may use the same key: keys are per user.
    $ana = User::factory()->create();
    $anaChecking = Account::factory()->for($ana)->create();
    $anaSavings = Account::factory()->for($ana)->create();
    $theirs = app(Ledger::class)->save($ana, new Entry(TransactionType::Transfer, Money::parse('1,00'), CarbonImmutable::today(), 'x', $anaChecking->id, toAccountId: $anaSavings->id, submissionKey: 'form-1'));
    expect($theirs->id)->not->toBe($first->id);

    $edited = app(Ledger::class)->save($this->user, $entry('Pagamento corrigido', 'form-1'), $first);
    expect($edited->fresh()->description)->toBe('Pagamento corrigido');
});
