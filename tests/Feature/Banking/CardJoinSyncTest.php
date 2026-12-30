<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Dashboard\DashboardReport;
use App\Finance\Ledger;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Banking\BankConnections;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\Category;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
| A sync has nobody looking at a preview: the payment it brings to a card does not take an
| expense of the bank account along by itself. It waits on the connections page, where the
| person joins them into one transfer or leaves them apart, as an uploaded statement asks.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    // Nothing on this card yet, so the statement of the bank account cannot tell what the payment was.
    $this->card = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
    $this->bills = Category::factory()->for($this->user)->create(['name' => 'Contas fixas', 'kind' => CategoryKind::Expense]);

    app(StatementImporter::class)->import($this->user, $this->checking, [
        new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAGTO FATURA CARTAO AZUL'),
    ], 'extrato.csv', 'csv');
    $this->expense = Transaction::query()->where('account_id', $this->checking->id)->sole();
    $this->expense->forceFill(['category_id' => $this->bills->id])->save();

    // A provider that answers what the test says, by external account.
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
});

function cardCredit(Account $card): Transaction
{
    return Transaction::query()->where('account_id', $card->id)->where('amount', 70000)->sole();
}

it('leaves the expense of the bank account alone and asks on the connections page', function () {
    expect(app(BankSync::class)->sync($this->connection))->toBe(2);

    $credit = cardCredit($this->card);
    $pending = PendingCardJoin::query()->sole();

    expect($this->expense->fresh()->type)->toBe(TransactionType::Expense)
        ->and($this->expense->fresh()->category_id)->toBe($this->bills->id)
        ->and($credit->type)->toBe(TransactionType::Income)
        ->and($credit->transfer_id)->toBeNull()
        ->and([$pending->bank_connection_id, $pending->credit_id, $pending->expense_id])->toBe([$this->connection->id, $credit->id, $this->expense->id]);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('1 pagamento de fatura para confirmar')
        ->assertSee('Despesa “PAGTO FATURA CARTAO AZUL” de Corrente em 10/12/2026, em Contas fixas')
        ->assertSee('pagos em Cartão Azul em 10/12/2026');

    // Syncing again reads the same days: nothing new to ask.
    expect(app(BankSync::class)->sync($this->connection))->toBe(0)
        ->and(PendingCardJoin::query()->count())->toBe(1);
});

it('joins them into one transfer when the person confirms, and the undo gives the category back', function () {
    app(BankSync::class)->sync($this->connection);
    $pending = PendingCardJoin::query()->sole();

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('joinCardPayment', $pending->id)
        ->assertSet('problem', null)
        ->assertSet('notice', 'Juntados: "PAGTO FATURA CARTAO AZUL" de Corrente virou a transferência que pagou Cartão Azul. Para desfazer, abra o lançamento e escolha "Não é, voltar a ser despesa".')
        ->assertDontSee('pagamento de fatura para confirmar');

    $expense = $this->expense->fresh();
    $credit = cardCredit($this->card);

    expect($expense->type)->toBe(TransactionType::Transfer)
        ->and($credit->type)->toBe(TransactionType::Transfer)
        ->and($expense->transfer_id)->not->toBeNull()->toBe($credit->transfer_id)
        ->and($expense->category_id)->toBeNull()
        ->and($expense->category_before_join_id)->toBe($this->bills->id)
        ->and(app(DashboardReport::class)->for($this->user)->expenses->cents)->toBe(0)
        ->and(PendingCardJoin::query()->count())->toBe(0);

    $back = app(Ledger::class)->unmarkCardPayment($expense);

    expect($back->fresh()->type)->toBe(TransactionType::Expense)
        ->and($back->fresh()->category_id)->toBe($this->bills->id)
        ->and(cardCredit($this->card)->type)->toBe(TransactionType::Income);

    // Taken back, a later sync does not ask again.
    app(BankSync::class)->sync($this->connection);
    expect(PendingCardJoin::query()->count())->toBe(0);
});

it('keeps both as they came when the person says they are apart, for good', function () {
    app(BankSync::class)->sync($this->connection);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('keepCardPaymentApart', PendingCardJoin::query()->sole()->id)
        ->assertSet('notice', 'Ficaram separados: a despesa continua em Corrente e o pagamento em Cartão Azul. Se mudar de ideia, abra a despesa e escolha "É pagamento de fatura".')
        ->assertDontSee('pagamento de fatura para confirmar');

    expect($this->expense->fresh()->type)->toBe(TransactionType::Expense)
        ->and($this->expense->fresh()->category_id)->toBe($this->bills->id)
        ->and(cardCredit($this->card)->type)->toBe(TransactionType::Income);

    // Kept as left apart: syncing again offers nothing.
    app(BankSync::class)->sync($this->connection);
    expect(PendingCardJoin::query()->open()->count())->toBe(0)
        ->and(PendingCardJoin::query()->sole()->dismissed_at)->not->toBeNull();
});

it('settles the pair joined by hand, and does not ask again after the undo', function () {
    app(BankSync::class)->sync($this->connection);
    $pending = PendingCardJoin::query()->sole();
    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('1 pagamento de fatura para confirmar');

    // Marked as the card payment in Lançamentos: the payment of the card becomes its other side.
    app(Ledger::class)->markAsCardPayment($this->user, $this->expense->fresh(), $this->card->id);
    $transfer = $this->expense->fresh()->transfer_id;

    expect(cardCredit($this->card)->transfer_id)->toBe($transfer)
        ->and(PendingCardJoin::query()->count())->toBe(0);

    $component->call('joinCardPayment', $pending->id)
        ->assertSet('problem', 'Este pagamento já foi resolvido em outra tela.')
        ->call('keepCardPaymentApart', $pending->id)
        ->assertSet('problem', 'Este pagamento já foi resolvido em outra tela.');

    expect($this->expense->fresh()->transfer_id)->toBe($transfer);

    // Taken back by hand, it is what the person decided: the connections page stays quiet.
    app(Ledger::class)->unmarkCardPayment($this->expense->fresh());

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertDontSee('pagamento de fatura para confirmar');
});

it('does not join an expense that changed since the sync', function () {
    app(BankSync::class)->sync($this->connection);
    $pending = PendingCardJoin::query()->sole();
    Transaction::query()->whereKey($this->expense->id)->update(['amount' => -65000]);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('joinCardPayment', $pending->id)
        ->assertSet('problem', 'Nada foi juntado: o pagamento ou a despesa mudou desde a sincronização. Confira os dois na lista de lançamentos.')
        ->assertDontSee('pagamento de fatura para confirmar');

    expect($this->expense->fresh()->type)->toBe(TransactionType::Expense)
        ->and(cardCredit($this->card)->transfer_id)->toBeNull()
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('counts every payment waiting', function () {
    $second = Account::factory()->for($this->user)->create(['name' => 'Poupança']);
    app(StatementImporter::class)->import($this->user, $second, [
        new StatementLine(CarbonImmutable::parse('2026-12-15'), Money::parse('-300,00'), 'PAGTO FATURA CARTAO AZUL'),
    ], 'extrato.csv', 'csv');
    $this->provider->lines['card'][] = new StatementLine(CarbonImmutable::parse('2026-12-15'), Money::parse('300,00'), 'PAGAMENTO RECEBIDO', 'c-3');

    app(BankSync::class)->sync($this->connection);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('2 pagamentos de fatura para confirmar');
});

it('lets only the owner of the connection decide', function () {
    app(BankSync::class)->sync($this->connection);
    $pending = PendingCardJoin::query()->sole();
    $stranger = User::factory()->create();

    Livewire::actingAs($stranger)->test(BankConnections::class)
        ->assertDontSee('PAGTO FATURA CARTAO AZUL')
        ->call('joinCardPayment', $pending->id)
        ->assertNotFound();

    Livewire::actingAs($stranger)->test(BankConnections::class)
        ->call('keepCardPaymentApart', $pending->id)
        ->assertNotFound();

    expect($this->expense->fresh()->type)->toBe(TransactionType::Expense)
        ->and(PendingCardJoin::query()->count())->toBe(1);
});

it('still joins at once when the person imports the statement of the card by hand', function () {
    // The preview showed the expense and the person kept it ticked (null: all shown).
    app(StatementImporter::class)->import($this->user, $this->card, $this->provider->lines['card'], 'fatura.csv', 'csv');

    expect($this->expense->fresh()->type)->toBe(TransactionType::Transfer)
        ->and(PendingCardJoin::query()->count())->toBe(0);
});

it('still asks after the connection is closed', function () {
    app(BankSync::class)->sync($this->connection);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('disconnect', $this->connection->id)
        ->assertSee('1 pagamento de fatura para confirmar')
        ->call('joinCardPayment', PendingCardJoin::query()->sole()->id)
        ->assertSet('problem', null);

    expect($this->expense->fresh()->type)->toBe(TransactionType::Transfer);
});

it('keeps a closed connection with a payment to confirm on the list until it is settled', function () {
    app(BankSync::class)->sync($this->connection);

    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('disconnect', $this->connection->id)
        // Not folded away: the person has to see what waits.
        ->assertDontSeeHtml('data-closed-connections')
        ->assertSeeHtml('data-archive-blocked')
        ->assertDontSee('Remover da lista')
        ->call('archive', $this->connection->id)
        ->assertSet('problem', 'Ainda há 1 pagamento de fatura para confirmar nesta conexão. Junte ou deixe separado e então remova Banco Demonstração da lista.');

    expect($this->connection->fresh()->archived_at)->toBeNull();

    $component->call('keepCardPaymentApart', PendingCardJoin::query()->sole()->id)
        ->assertSee('1 conexão encerrada')
        ->assertSee('Remover da lista')
        ->call('archive', $this->connection->id)
        ->assertSet('problem', null);

    expect($this->connection->fresh()->archived_at)->not->toBeNull()
        ->and($this->expense->fresh()->type)->toBe(TransactionType::Expense);
});
