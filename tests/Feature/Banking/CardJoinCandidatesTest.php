<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\TransactionType;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Banking\BankConnections;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Livewire\Livewire;

/*
| The payment of an invoice may be any of a few expenses of the same amount around its date:
| the power bill debited the same day looks just like it. The sync offers its best guess; left
| apart, the next one is offered, until the person joins one or none is left.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->card = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);

    // Neither names the card; the power bill is dated closer to the payment, so it is the first guess.
    app(StatementImporter::class)->import($this->user, $this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'DEB AUT FATURA ENERGIA'),
        new StatementLine(CarbonImmutable::parse('2026-12-12'), Money::parse('-700,00'), 'PAGTO FATURA'),
    ], 'extrato.csv', 'csv');
    $this->power = Transaction::query()->where('account_id', $this->checking->id)->where('description', 'DEB AUT FATURA ENERGIA')->sole();
    $this->invoice = Transaction::query()->where('account_id', $this->checking->id)->where('description', 'PAGTO FATURA')->sole();

    $this->provider = new class extends FakeAggregator
    {
        /** @var array<string, list<StatementLine>> */
        public array $lines = [];

        public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
        {
            return $this->lines[$externalAccountId] ?? [];
        }
    };
    $this->provider->lines['card'] = [
        new StatementLine(CarbonImmutable::parse('2026-11-20'), Money::parse('-700,00'), 'Loja', 'c-1'),
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO', 'c-2'),
    ];
    app()->instance(FakeAggregator::class, $this->provider);

    $this->connection = BankConnection::factory()->for($this->user)->create();
    $link = new BankAccountLink(['external_account_id' => 'card', 'name' => 'Cartão', 'mask' => '•••• 0002']);
    $link->connection()->associate($this->connection);
    $link->account()->associate($this->card);
    $link->save();

    app(BankSync::class)->sync($this->connection);
    $this->credit = Transaction::query()->where('account_id', $this->card->id)->where('amount', 70000)->sole();
});

it('offers the next expense of the same amount when the first guess is left apart', function () {
    $first = PendingCardJoin::query()->sole();
    expect($first->expense_id)->toBe($this->power->id);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('keepCardPaymentApart', $first->id)
        ->assertSet('problem', null)
        ->assertSet('notice', 'Ficaram separados: a despesa continua em Corrente e o pagamento em Cartão Azul. Há outra despesa do mesmo valor que pode ser este pagamento: “PAGTO FATURA” de Corrente em 12/12/2026. Confira abaixo.')
        ->assertSee('1 pagamento de fatura para confirmar')
        ->assertSee('Despesa “PAGTO FATURA” de Corrente em 12/12/2026')
        ->assertDontSee('Despesa “DEB AUT FATURA ENERGIA”')
        ->call('joinCardPayment', PendingCardJoin::query()->open()->sole()->id)
        ->assertSet('problem', null)
        ->assertDontSee('pagamento de fatura para confirmar');

    $credit = $this->credit->fresh();

    expect($this->invoice->fresh()->type)->toBe(TransactionType::Transfer)
        ->and($this->invoice->fresh()->transfer_id)->toBe($credit->transfer_id)->not->toBeNull()
        ->and($this->power->fresh()->type)->toBe(TransactionType::Expense)
        ->and($this->power->fresh()->transfer_id)->toBeNull()
        // Joined: every pair of this payment is settled, the one left apart too.
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('asks no more once every candidate was left apart, also after another sync', function () {
    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('keepCardPaymentApart', PendingCardJoin::query()->sole()->id)
        ->call('keepCardPaymentApart', PendingCardJoin::query()->open()->sole()->id)
        ->assertSet('notice', 'Ficaram separados: a despesa continua em Corrente e o pagamento em Cartão Azul. Se mudar de ideia, abra a despesa e escolha "É pagamento de fatura".')
        ->assertDontSee('pagamento de fatura para confirmar');

    app(BankSync::class)->sync($this->connection);

    expect(PendingCardJoin::query()->open()->count())->toBe(0)
        ->and(PendingCardJoin::query()->pluck('expense_id')->sort()->values()->all())->toBe(collect([$this->power->id, $this->invoice->id])->sort()->values()->all())
        ->and($this->power->fresh()->type)->toBe(TransactionType::Expense)
        ->and($this->invoice->fresh()->type)->toBe(TransactionType::Expense)
        ->and($this->credit->fresh()->type)->toBe(TransactionType::Income);

    $component->call('disconnect', $this->connection->id)
        ->call('archive', $this->connection->id)
        ->assertSet('problem', null);
});

it('does not join a pair the person left apart from a page opened before', function () {
    $pending = PendingCardJoin::query()->sole();
    $stale = Livewire::actingAs($this->user)->test(BankConnections::class);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('keepCardPaymentApart', $pending->id);

    $stale->call('joinCardPayment', $pending->id)
        ->assertSet('problem', 'Este pagamento já foi resolvido em outra tela.')
        ->call('keepCardPaymentApart', $pending->id)
        ->assertSet('problem', 'Este pagamento já foi resolvido em outra tela.');

    expect($this->power->fresh()->type)->toBe(TransactionType::Expense)
        ->and($this->credit->fresh()->transfer_id)->toBeNull()
        // The next candidate is still the one to confirm.
        ->and(PendingCardJoin::query()->open()->sole()->expense_id)->toBe($this->invoice->id);
});

it('counts payments, not pairs, when one payment waits with two expenses', function () {
    // Brought by two syncs: each pair waits on its own.
    PendingCardJoin::query()->insert([
        'bank_connection_id' => $this->connection->id,
        'credit_id' => $this->credit->id,
        'expense_id' => $this->invoice->id,
        'created_at' => now(),
    ]);

    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('1 pagamento de fatura para confirmar')
        ->assertSee('Despesa “DEB AUT FATURA ENERGIA”')
        ->assertSee('Despesa “PAGTO FATURA”')
        ->call('disconnect', $this->connection->id)
        ->call('archive', $this->connection->id)
        ->assertSet('problem', 'Ainda há 1 pagamento de fatura para confirmar nesta conexão. Junte ou deixe separado e então remova Banco Demonstração da lista.');

    // Left apart, the first one offers no other: the second already waits.
    $component->call('keepCardPaymentApart', PendingCardJoin::query()->where('expense_id', $this->power->id)->sole()->id)
        ->assertSet('notice', 'Ficaram separados: a despesa continua em Corrente e o pagamento em Cartão Azul. Se mudar de ideia, abra a despesa e escolha "É pagamento de fatura".')
        ->assertSee('1 pagamento de fatura para confirmar')
        ->call('joinCardPayment', PendingCardJoin::query()->open()->sole()->id)
        ->assertSet('problem', null);

    expect($this->invoice->fresh()->type)->toBe(TransactionType::Transfer)
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('never stores the same pair twice', function () {
    $pending = PendingCardJoin::query()->sole();

    expect(fn () => PendingCardJoin::query()->insert([
        'bank_connection_id' => $this->connection->id,
        'credit_id' => $pending->credit_id,
        'expense_id' => $pending->expense_id,
        'created_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('joins one of two pairs waiting for the same payment and settles the other', function () {
    PendingCardJoin::query()->insert([
        'bank_connection_id' => $this->connection->id,
        'credit_id' => $this->credit->id,
        'expense_id' => $this->invoice->id,
        'created_at' => now(),
    ]);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('joinCardPayment', PendingCardJoin::query()->where('expense_id', $this->invoice->id)->sole()->id)
        ->assertSet('problem', null)
        ->assertDontSee('pagamento de fatura para confirmar');

    expect($this->invoice->fresh()->type)->toBe(TransactionType::Transfer)
        ->and($this->power->fresh()->type)->toBe(TransactionType::Expense)
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('does not offer an expense another payment already waits with', function () {
    // Another payment of the same amount on the card, already paired with the invoice payment.
    $other = Transaction::factory()->for($this->card)->create([
        'type' => TransactionType::Income,
        'amount' => Money::fromCents(70000),
        'occurred_on' => '2026-12-12',
        'description' => 'PAGAMENTO RECEBIDO',
        'paid' => true,
    ]);
    PendingCardJoin::query()->insert([
        'bank_connection_id' => $this->connection->id,
        'credit_id' => $other->id,
        'expense_id' => $this->invoice->id,
        'created_at' => now(),
    ]);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('keepCardPaymentApart', PendingCardJoin::query()->where('credit_id', $this->credit->id)->sole()->id)
        ->assertSet('notice', 'Ficaram separados: a despesa continua em Corrente e o pagamento em Cartão Azul. Se mudar de ideia, abra a despesa e escolha "É pagamento de fatura".');

    expect(PendingCardJoin::query()->where('credit_id', $this->credit->id)->open()->count())->toBe(0)
        ->and(PendingCardJoin::query()->where('credit_id', $other->id)->open()->sole()->expense_id)->toBe($this->invoice->id);
});
