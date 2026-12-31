<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\TransactionType;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Livewire\Banking\BankConnections;
use App\Livewire\Imports\ImportStatement;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
| Two payments of cards may each look like the same expense of the bank account. A sync offers
| that expense with one of them only: joining either pair would otherwise take the other along
| without a word. Left apart, the expense goes to the payment that waited for it.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente']);

    $this->provider = new class extends FakeAggregator
    {
        /** @var array<string, list<StatementLine>> */
        public array $lines = [];

        public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
        {
            return $this->lines[$externalAccountId] ?? [];
        }
    };
    app()->instance(FakeAggregator::class, $this->provider);

    $this->connection = BankConnection::factory()->for($this->user)->create();

    $this->link = function (string $external, Account $account): void {
        $link = new BankAccountLink(['external_account_id' => $external, 'name' => $external, 'mask' => '•••• 0002']);
        $link->connection()->associate($this->connection);
        $link->account()->associate($account);
        $link->save();
    };

    // The payment a sync brought from the line of this external id.
    $this->paidOn = fn (Account $card, string $externalId): Transaction => Transaction::query()
        ->where('account_id', $card->id)
        ->where('import_key', StatementImporter::keys([
            new StatementLine(CarbonImmutable::today(), Money::parse('1,00'), '', $this->connection->provider.':'.$externalId),
        ])[0])
        ->sole();
});

describe('two cards paid on the same day, one expense', function () {
    beforeEach(function () {
        $this->blue = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);
        $this->green = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Verde']);

        // Names neither card: it may be the payment of either.
        app(StatementImporter::class)->import($this->user, $this->checking, [
            new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'PAGTO FATURA'),
        ], 'extrato.csv', 'csv');
        $this->expense = Transaction::query()->where('account_id', $this->checking->id)->sole();

        foreach (['blue' => $this->blue, 'green' => $this->green] as $external => $card) {
            $this->provider->lines[$external] = [
                new StatementLine(CarbonImmutable::parse('2026-11-20'), Money::parse('-700,00'), 'Loja', "{$external}-1"),
                new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO', "{$external}-2"),
            ];
            ($this->link)($external, $card);
        }

        app(BankSync::class)->sync($this->connection);
        $this->blueCredit = ($this->paidOn)($this->blue, 'blue-2');
        $this->greenCredit = ($this->paidOn)($this->green, 'green-2');
    });

    it('offers the expense with one payment only', function () {
        $pending = PendingCardJoin::query()->sole();

        expect([$pending->credit_id, $pending->expense_id])->toBe([$this->blueCredit->id, $this->expense->id]);

        Livewire::actingAs($this->user)->test(BankConnections::class)
            ->assertSee('1 pagamento de fatura para confirmar');

        // Reading the same days again changes nothing.
        app(BankSync::class)->sync($this->connection);
        expect(PendingCardJoin::query()->count())->toBe(1);
    });

    it('gives the expense to the other payment on the next sync once the first pair is left apart', function () {
        Livewire::actingAs($this->user)->test(BankConnections::class)
            ->call('keepCardPaymentApart', PendingCardJoin::query()->sole()->id)
            ->assertSet('problem', null)
            ->assertDontSee('pagamento de fatura para confirmar');

        app(BankSync::class)->sync($this->connection);

        $open = PendingCardJoin::query()->open()->sole();
        expect([$open->credit_id, $open->expense_id])->toBe([$this->greenCredit->id, $this->expense->id]);

        Livewire::actingAs($this->user)->test(BankConnections::class)
            ->assertSee('1 pagamento de fatura para confirmar')
            ->call('joinCardPayment', $open->id)
            ->assertSet('problem', null);

        expect($this->expense->fresh()->transfer_id)->not->toBeNull()->toBe($this->greenCredit->fresh()->transfer_id)
            ->and($this->blueCredit->fresh()->type)->toBe(TransactionType::Income);

        // The pair left apart is never offered again.
        app(BankSync::class)->sync($this->connection);
        expect(PendingCardJoin::query()->open()->count())->toBe(0);
    });

    it('does not offer the expense to a payment that came in before the pair was waiting', function () {
        // Brought earlier: whatever it could be, the person already had the chance to say.
        $this->greenCredit->forceFill(['created_at' => now()->subDay()])->save();

        Livewire::actingAs($this->user)->test(BankConnections::class)
            ->call('keepCardPaymentApart', PendingCardJoin::query()->sole()->id);

        app(BankSync::class)->sync($this->connection);
        expect(PendingCardJoin::query()->open()->count())->toBe(0);
    });

    it('keeps a line of an uploaded statement an expense when the person unticks the join', function () {
        Livewire::actingAs($this->user)->test(ImportStatement::class)
            ->set('accountId', (string) $this->checking->id)
            ->set('file', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Histórico;Valor\n10/12/2026;PAGTO FATURA CARTAO AZUL;-700,00"))
            ->call('analyze')
            ->set('join', [])
            ->call('confirm')
            ->assertSet('notice', '1 lançamento importado em Corrente.');

        $line = Transaction::query()->where('account_id', $this->checking->id)->where('description', 'PAGTO FATURA CARTAO AZUL')->sole();
        $pending = PendingCardJoin::query()->open()->sole();

        expect($line->type)->toBe(TransactionType::Expense)
            ->and($line->transfer_id)->toBeNull()
            ->and(Transaction::query()->where('type', TransactionType::Transfer)->exists())->toBeFalse()
            ->and([$pending->credit_id, $pending->expense_id])->toBe([$this->blueCredit->id, $this->expense->id]);
    });

    it('takes nothing from the other payment when the first pair is joined', function () {
        Livewire::actingAs($this->user)->test(BankConnections::class)
            ->call('joinCardPayment', PendingCardJoin::query()->sole()->id)
            ->assertSet('problem', null);

        expect($this->expense->fresh()->transfer_id)->toBe($this->blueCredit->fresh()->transfer_id)
            ->and($this->greenCredit->fresh()->type)->toBe(TransactionType::Income)
            ->and($this->greenCredit->fresh()->transfer_id)->toBeNull();

        app(BankSync::class)->sync($this->connection);
        expect(PendingCardJoin::query()->count())->toBe(0);
    });
});

describe('a second payment of the same card arriving later', function () {
    beforeEach(function () {
        $this->card = Account::factory()->for($this->user)->creditCard()->create(['name' => 'Cartão Azul']);

        // The power bill is dated closer to the payments, so it is the first guess.
        app(StatementImporter::class)->import($this->user, $this->checking, [
            new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('-700,00'), 'DEB AUT FATURA ENERGIA'),
            new StatementLine(CarbonImmutable::parse('2026-12-12'), Money::parse('-700,00'), 'PAGTO FATURA'),
        ], 'extrato.csv', 'csv');
        $this->power = Transaction::query()->where('account_id', $this->checking->id)->where('description', 'DEB AUT FATURA ENERGIA')->sole();
        $this->invoice = Transaction::query()->where('account_id', $this->checking->id)->where('description', 'PAGTO FATURA')->sole();

        $this->provider->lines['card'] = [
            new StatementLine(CarbonImmutable::parse('2026-11-20'), Money::parse('-1.400,00'), 'Loja', 'c-1'),
            new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO', 'c-2'),
        ];
        ($this->link)('card', $this->card);
        app(BankSync::class)->sync($this->connection);

        $this->provider->lines['card'][] = new StatementLine(CarbonImmutable::parse('2026-12-10'), Money::parse('700,00'), 'PAGAMENTO RECEBIDO', 'c-3');
        app(BankSync::class)->sync($this->connection);

        $this->first = ($this->paidOn)($this->card, 'c-2');
        $this->second = ($this->paidOn)($this->card, 'c-3');
    });

    it('offers the second payment the next expense, not the one the first waits with', function () {
        $pairs = PendingCardJoin::query()->orderBy('id')->get()->map(fn (PendingCardJoin $pair): array => [$pair->credit_id, $pair->expense_id])->all();

        expect($pairs)->toBe([
            [$this->first->id, $this->power->id],
            [$this->second->id, $this->invoice->id],
        ]);
    });

    it('keeps the second pair waiting when the first is joined', function () {
        Livewire::actingAs($this->user)->test(BankConnections::class)
            ->call('joinCardPayment', PendingCardJoin::query()->where('credit_id', $this->first->id)->sole()->id)
            ->assertSet('problem', null)
            ->assertSee('1 pagamento de fatura para confirmar')
            ->assertSee('Despesa “PAGTO FATURA” de Corrente em 12/12/2026');

        $open = PendingCardJoin::query()->open()->sole();
        expect([$open->credit_id, $open->expense_id])->toBe([$this->second->id, $this->invoice->id]);
    });
});
