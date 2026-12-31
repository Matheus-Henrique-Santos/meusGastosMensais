<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\InvoiceStatus;
use App\Finance\InvoiceSummary;
use App\Finance\Ledger;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Banking\BankConnections;
use App\Livewire\Cards\CardInvoices;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
| A payment a sync brought to the card, still waiting to be joined with the expense of the
| bank account, is not a confirmed payment yet: the invoice shows it apart ("a confirmar"),
| out of the total and of what was paid, and paying now does not suggest the same money again.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    // Closes on the 3rd and is due on the 10th: the purchase of 20/11 is on the invoice of December.
    $this->card = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);

    app(StatementImporter::class)->import($this->user, $this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAGTO FATURA CARTAO AZUL'),
    ], 'extrato.csv', 'csv');

    $provider = new class extends FakeAggregator
    {
        public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
        {
            return [
                new StatementLine(CarbonImmutable::parse('2026-11-20'), Money::parse('-700,00'), 'Loja', 'c-1'),
                new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO', 'c-2'),
            ];
        }
    };
    app()->instance(FakeAggregator::class, $provider);

    $this->connection = BankConnection::factory()->for($this->user)->create();
    $link = new BankAccountLink(['external_account_id' => 'card', 'name' => 'Cartão', 'mask' => '•••• 0002']);
    $link->connection()->associate($this->connection);
    $link->account()->associate($this->card);
    $link->save();

    app(BankSync::class)->sync($this->connection);

    $this->credit = Transaction::query()->where('account_id', $this->card->id)->where('amount', 70000)->sole();
    $this->purchase = Transaction::query()->where('account_id', $this->card->id)->where('amount', -70000)->sole();
    $this->pending = PendingCardJoin::query()->sole();

    $this->summaryOf = function (bool $apart): InvoiceSummary {
        $found = array_values(array_filter(
            InvoiceSummary::forCard($this->card, awaitingApart: $apart),
            fn (InvoiceSummary $summary): bool => $summary->invoice->id === $this->purchase->invoice_id,
        ));

        return $found[0];
    };
});

it('keeps the payment waiting to be joined out of the total and of what was paid', function () {
    // The payment went to the invoice it pays, the same one as the purchase.
    expect($this->credit->invoice_id)->toBe($this->purchase->invoice_id);

    $summary = ($this->summaryOf)(true);

    expect($summary->total->cents)->toBe(70000)
        ->and($summary->paid->cents)->toBe(0)
        ->and($summary->awaiting->cents)->toBe(70000)
        ->and($summary->remaining()->cents)->toBe(70000)
        ->and($summary->remainingAfterAwaiting()->cents)->toBe(0)
        // Past the due day, but not overdue: what it owes came to the card, to be confirmed.
        ->and($summary->status())->toBe(InvoiceStatus::AwaitingConfirmation);
});

it('leaves the ledger counting the payment as it did, to point payments at invoices', function () {
    $summary = ($this->summaryOf)(false);

    expect($summary->total->cents)->toBe(0)
        ->and($summary->awaiting->cents)->toBe(0)
        ->and($summary->remainingAfterAwaiting()->cents)->toBe(0)
        ->and($summary->status())->toBe(InvoiceStatus::Paid);
});

it('shows the payment apart on the invoice and asks to confirm it instead of paying again', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['fatura' => '2026-12'])
        ->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->assertSee('Pagamento de R$ 700,00 a confirmar')
        ->assertSee('+ R$ 700,00 a confirmar')
        ->assertSee('Pagamento a confirmar')
        ->assertSeeHtml('data-status>A confirmar</span>')
        ->assertDontSee('Vencida')
        ->assertDontSee('Pagar fatura')
        ->assertSee('Confirmar pagamento')
        // The ledger counts that payment already and would refuse the invoice as paid.
        ->call('openPayment')
        ->assertSet('showPayment', false)
        ->assertSet('problem', 'O pagamento a confirmar já cobre esta fatura: confirme em Conexões bancárias.')
        ->set('payFrom', (string) $this->checking->id)
        ->set('payAmount', '700,00')
        ->set('payOn', '2026-12-20')
        ->call('pay')
        ->assertHasNoErrors();

    expect(Transaction::query()->whereNotNull('transfer_id')->count())->toBe(0);
});

it('suggests the difference when the payment waiting covers only part of the invoice', function () {
    app(Ledger::class)->purchase($this->user, new Entry(TransactionType::Expense, Money::parse('50,00'), CarbonImmutable::parse('2026-11-25'), 'Farmácia', $this->card->id));

    $summary = ($this->summaryOf)(true);

    expect($summary->total->cents)->toBe(75000)
        ->and($summary->awaiting->cents)->toBe(70000)
        ->and($summary->remainingAfterAwaiting()->cents)->toBe(5000)
        ->and($summary->status())->toBe(InvoiceStatus::Overdue);

    Livewire::actingAs($this->user)
        ->withQueryParams(['fatura' => '2026-12'])
        ->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->call('openPayment')
        ->assertSet('payAmount', '50,00')
        ->assertSee('já chegaram ao cartão e esperam você confirmar em Conexões bancárias')
        ->set('payFrom', (string) $this->checking->id)
        ->call('pay')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Pagamento de R$ 50,00 registrado.');

    $summary = ($this->summaryOf)(true);

    expect($summary->paid->cents)->toBe(5000)
        ->and($summary->remainingAfterAwaiting()->cents)->toBe(0)
        ->and($summary->status())->toBe(InvoiceStatus::AwaitingConfirmation);
});

it('carries what the payment waiting leaves over to the next invoice, as the ledger does', function () {
    // December owes 500 and January 200: the 700 that came to the card pay both.
    $this->purchase->forceFill(['amount' => Money::fromCents(-50000)])->save();
    app(Ledger::class)->purchase($this->user, new Entry(TransactionType::Expense, Money::parse('200,00'), CarbonImmutable::parse('2026-12-05'), 'Mercado', $this->card->id));
    $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00'));

    [$december, $january] = InvoiceSummary::forCard($this->card, awaitingApart: true);

    expect([$december->total->cents, $december->awaiting->cents, $december->remainingAfterAwaiting()->cents, $december->awaitingLeft()->cents])->toBe([50000, 70000, 0, 20000])
        ->and([$january->total->cents, $january->awaitingCarried->cents, $january->remainingAfterAwaiting()->cents])->toBe([20000, 20000, 0])
        ->and($january->status())->toBe(InvoiceStatus::AwaitingConfirmation);

    // What the screen suggests paying is what the ledger, counting the payment already, sees owed.
    foreach (InvoiceSummary::forCard($this->card) as $i => $ledger) {
        expect(InvoiceSummary::forCard($this->card, awaitingApart: true)[$i]->remainingAfterAwaiting()->cents)->toBe($ledger->remaining()->cents);
    }

    Livewire::actingAs($this->user)
        ->withQueryParams(['fatura' => '2027-01'])
        ->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->assertSee('Crédito de R$ 200,00 a confirmar trazido da fatura anterior')
        ->assertDontSee('Pagar fatura');
});

it('counts the payment as paid once it is joined with the expense of the bank', function () {
    Livewire::actingAs($this->user)->test(BankConnections::class)->call('joinCardPayment', $this->pending->id);

    $summary = ($this->summaryOf)(true);

    expect($summary->total->cents)->toBe(70000)
        ->and($summary->paid->cents)->toBe(70000)
        ->and($summary->awaiting->cents)->toBe(0)
        ->and($summary->status())->toBe(InvoiceStatus::Paid);

    Livewire::actingAs($this->user)
        ->withQueryParams(['fatura' => '2026-12'])
        ->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->assertDontSee('a confirmar')
        ->assertSeeHtml('data-status>Paga</span>');
});

it('goes back to counting the credit as before when the person leaves them apart', function () {
    Livewire::actingAs($this->user)->test(BankConnections::class)->call('keepCardPaymentApart', $this->pending->id);

    $summary = ($this->summaryOf)(true);

    expect($summary->awaiting->cents)->toBe(0)
        ->and($summary->total->cents)->toBe(($this->summaryOf)(false)->total->cents)
        ->and($summary->status())->toBe(InvoiceStatus::Paid);

    Livewire::actingAs($this->user)
        ->withQueryParams(['fatura' => '2026-12'])
        ->test(CardInvoices::class, ['accountId' => $this->card->id])
        ->assertDontSee('a confirmar');
});
