<?php

use App\Banking\BankSync;
use App\Banking\Drivers\FakeAggregator;
use App\Enums\CategoryKind;
use App\Enums\ConnectionStatus;
use App\Finance\AccountBalances;
use App\Jobs\SyncBankConnection;
use App\Livewire\Banking\BankConnections;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\CategorizationRule;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));

    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
    $this->connection = BankConnection::factory()->for($this->user)->create();
    $this->link = linkFor($this->connection, 'checking', $this->account);
    $this->sync = app(BankSync::class);
});

function linkFor(BankConnection $connection, string $external, ?Account $account = null): BankAccountLink
{
    $link = new BankAccountLink(['external_account_id' => $external, 'name' => ucfirst($external), 'mask' => '•••• 0001']);
    $link->connection()->associate($connection);
    $link->account()->associate($account);
    $link->save();

    return $link;
}

it('gives the same lines with the same ids for the same connection and dates', function () {
    $driver = new FakeAggregator;
    $since = CarbonImmutable::parse('2026-11-01');

    $first = $driver->transactions($this->connection, 'checking', $since);
    $second = $driver->transactions($this->connection, 'checking', $since);

    expect($first)->not->toBeEmpty()
        ->and(array_map(fn ($line) => [$line->externalId, $line->amount->cents], $first))
        ->toBe(array_map(fn ($line) => [$line->externalId, $line->amount->cents], $second))
        ->and(collect($first)->pluck('externalId')->unique())->toHaveCount(count($first))
        ->and(collect($first)->every(fn ($line) => $line->date->gte($since) && $line->date->lte(today())))->toBeTrue();
});

it('imports the movements of linked accounts through the statement importer', function () {
    $expected = (new FakeAggregator)->transactions($this->connection, 'checking', today()->toImmutable()->subDays(BankSync::INITIAL_DAYS));

    $written = $this->sync->sync($this->connection);

    $total = array_sum(array_map(fn ($line) => $line->amount->cents, $expected));

    expect($written)->toBe(count($expected))
        ->and(Transaction::query()->where('account_id', $this->account->id)->count())->toBe(count($expected))
        ->and(Transaction::query()->where('paid', false)->exists())->toBeFalse()
        ->and(app(AccountBalances::class)->for($this->user)[$this->account->id]->cents)->toBe($total)
        ->and(ImportBatch::query()->sole()->only('format', 'filename'))->toBe(['format' => 'api', 'filename' => 'Banco Demonstração · Checking'])
        ->and($this->link->fresh()->synced_through->toDateString())->toBe('2026-12-05')
        ->and($this->connection->fresh()->last_synced_at)->not->toBeNull();
});

it('never duplicates when it runs again, even after more days have passed', function () {
    $this->sync->sync($this->connection);
    $count = Transaction::query()->count();

    expect($this->sync->sync($this->connection))->toBe(0)
        ->and(Transaction::query()->count())->toBe($count);

    // Ten days later only the new days come in; the overlap re-read is skipped by the keys.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    $new = (new FakeAggregator)->transactions($this->connection, 'checking', CarbonImmutable::parse('2026-12-06'));

    expect($this->sync->sync($this->connection))->toBe(count($new))
        ->and(Transaction::query()->count())->toBe($count + count($new));
});

it('does not bring back a movement the person deleted', function () {
    $this->sync->sync($this->connection);
    $count = Transaction::query()->count();

    // Inside the days every sync reads again.
    $deleted = Transaction::query()->orderByDesc('occurred_on')->firstOrFail();
    Livewire::actingAs($this->user)->test(TransactionList::class)->call('delete', $deleted->id);

    expect($this->sync->sync($this->connection))->toBe(0)
        ->and(Transaction::query()->count())->toBe($count - 1);
});

it('namespaces the provider ids so they never clash with statement files', function () {
    $this->sync->sync($this->connection);

    $line = (new FakeAggregator)->transactions($this->connection, 'checking', CarbonImmutable::parse('2026-11-05'))[0];

    expect(Transaction::query()->where('import_key', 'f:'.hash('sha256', 'demo:'.$line->externalId))->exists())->toBeTrue();
});

it('ignores external accounts not linked, archived or belonging to someone else', function () {
    linkFor($this->connection, 'savings');
    $this->link->account()->associate(Account::factory()->for($this->user)->archived()->create())->save();

    expect($this->sync->sync($this->connection))->toBe(0);

    $stranger = Account::factory()->create();
    $this->link->account()->associate($stranger)->save();

    expect($this->sync->sync($this->connection))->toBe(0)
        ->and(Transaction::query()->count())->toBe(0);
});

it('applies the categorisation rules to synced movements', function () {
    $rent = Category::factory()->for($this->user)->create(['name' => 'Moradia', 'kind' => CategoryKind::Expense]);
    CategorizationRule::factory()->for($this->user)->for($rent)->create(['contains' => 'aluguel']);

    $this->sync->sync($this->connection);

    expect(Transaction::query()->where('description', 'Aluguel')->pluck('category_id')->unique()->all())->toBe([$rent->id]);
});

it('marks the connection as failing when the provider is down, and recovers', function () {
    $broken = BankConnection::factory()->for($this->user)->broken()->create();
    linkFor($broken, 'checking', Account::factory()->for($this->user)->create());

    expect($this->sync->sync($broken))->toBe(0)
        ->and($broken->fresh()->status)->toBe(ConnectionStatus::Failing)
        ->and($broken->fresh()->last_error)->toBe('O banco de demonstração está fora do ar.');

    $this->connection->forceFill(['status' => ConnectionStatus::Failing, 'last_error' => 'x'])->save();
    $this->sync->sync($this->connection);

    expect($this->connection->fresh()->only('status', 'last_error'))->toBe(['status' => ConnectionStatus::Active, 'last_error' => null]);
});

it('does nothing for a disconnected connection', function () {
    $this->connection->forceFill(['status' => ConnectionStatus::Disconnected])->save();

    SyncBankConnection::dispatchSync($this->connection);

    expect(Transaction::query()->count())->toBe(0);
});

it('stores amounts in cents with the sign of the bank', function () {
    $this->sync->sync($this->connection);

    $salary = Transaction::query()->where('description', 'Salário Empresa Exemplo')->firstOrFail();
    $rent = Transaction::query()->where('description', 'Aluguel')->firstOrFail();

    expect([$salary->amount->cents, $rent->amount->cents])->toBe([Money::parse('6.500,00')->cents, Money::parse('-1.800,00')->cents]);
});

it('reads the whole first period again for another account', function () {
    $this->sync->sync($this->connection);
    $count = Transaction::query()->where('account_id', $this->account->id)->count();
    $right = Account::factory()->for($this->user)->create(['name' => 'Conta certa']);

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('link', $this->link->id, (string) $right->id)
        ->assertSet('notice', 'Checking → Conta certa. A próxima sincronização traz os últimos 90 dias.')
        ->assertSee('Mover o que já tinha vindo?')
        ->assertSee('Se deixar, a próxima sincronização traz esses lançamentos de novo, agora para')
        ->call('keepImported')
        ->assertDontSee('Mover o que já tinha vindo?')
        ->assertSet('notice', "Os lançamentos ficaram em {$this->account->name}. A próxima sincronização traz de novo os mesmos dias para Conta certa: exclua os repetidos de uma das contas.")
        // Esc on a dialog already gone says nothing more.
        ->set('notice', null)
        ->call('keepImported')
        ->assertSet('notice', null)
        // Choosing the same account again changes nothing.
        ->call('link', $this->link->id, (string) $right->id)
        ->assertSet('problem', null);

    $this->sync->sync($this->connection->fresh());

    expect(Transaction::query()->where('account_id', $right->id)->count())->toBe($count)
        ->and(Transaction::query()->where('account_id', $this->account->id)->count())->toBe($count);
});

it('moves what had come to another account, deletions and categories included', function () {
    $this->sync->sync($this->connection);
    $count = Transaction::query()->count();
    $food = Category::factory()->for($this->user)->create(['kind' => CategoryKind::Expense]);
    [$deleted, $categorised] = Transaction::query()->where('type', 'expense')->orderByDesc('occurred_on')->limit(2)->get()->all();
    $categorised->category()->associate($food)->save();
    $typed = Transaction::factory()->for($this->user)->for($this->account)->create();
    $right = Account::factory()->for($this->user)->create(['name' => 'Conta certa']);

    Livewire::actingAs($this->user)->test(TransactionList::class)->call('delete', $deleted->id);
    Livewire::test(BankConnections::class)
        ->call('link', $this->link->id, (string) $right->id)
        ->assertSet('moveOffer.count', $count - 1)
        ->call('moveImported')
        ->assertSet('moveOffer', null)
        ->assertSet('notice', ($count - 1).' lançamentos foram de Corrente para Conta certa. A próxima sincronização não repete nenhum.')
        ->call('moveImported')
        ->assertNotFound();

    expect($this->sync->sync($this->connection->fresh()))->toBe(0)
        ->and(Transaction::query()->where('account_id', $right->id)->count())->toBe($count - 1)
        ->and(Transaction::query()->where('account_id', $this->account->id)->sole()->id)->toBe($typed->id)
        ->and($categorised->fresh()->only('account_id', 'category_id'))->toBe(['account_id' => $right->id, 'category_id' => $food->id])
        ->and(ImportBatch::query()->pluck('account_id')->unique()->all())->toBe([$right->id]);
});

it('offers the move after the link was removed first, and leaves behind what already arrived', function () {
    $this->sync->sync($this->connection);
    $count = Transaction::query()->count();
    $right = Account::factory()->for($this->user)->create(['name' => 'Conta certa']);

    $screen = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('link', $this->link->id, '')
        ->assertSet('moveOffer', null)
        ->call('link', $this->link->id, (string) $right->id)
        ->assertSet('moveOffer.count', $count);

    // Synced before answering: everything is on both sides, nothing is left to move.
    $this->sync->sync($this->connection->fresh());
    $screen->call('moveImported')->assertSet('problem', 'Nada foi movido: uma sincronização já trouxe os lançamentos para a conta nova. Exclua os repetidos em Corrente.');

    expect(Transaction::query()->where('account_id', $this->account->id)->count())->toBe($count);
});

it('says what stayed on both accounts when only part could move', function () {
    $this->sync->sync($this->connection);
    $count = Transaction::query()->count();
    $right = Account::factory()->for($this->user)->create(['name' => 'Conta certa']);
    $screen = Livewire::actingAs($this->user)->test(BankConnections::class)->call('link', $this->link->id, (string) $right->id);

    // One of them got to the new account first.
    $copied = Transaction::query()->orderBy('id')->firstOrFail();
    $copy = $copied->replicate();
    $copy->account_id = $right->id;
    $copy->import_batch_id = null;
    $copy->save();

    $screen->call('moveImported')->assertSet('notice', ($count - 1).' lançamentos foram de Corrente para Conta certa. 1 repetido continua em Corrente: exclua de lá.');
});

it('writes nothing to the old account when the link changed while the bank was answering', function () {
    $right = Account::factory()->for($this->user)->create();
    $moved = false;

    // The first thing the import of this account does is wait for the person's lock.
    DB::listen(function ($query) use ($right, &$moved): void {
        if (! $moved && str_contains($query->sql, 'for no key update')) {
            $moved = true;
            BankAccountLink::query()->whereKey($this->link->id)->update(['account_id' => $right->id, 'synced_through' => null]);
        }
    });

    expect($this->sync->sync($this->connection))->toBe(0)
        ->and($moved)->toBeTrue()
        ->and(Transaction::query()->count())->toBe(0);
});

it('never offers to move to or from a card, nor what another connection feeds', function () {
    $this->sync->sync($this->connection);
    $card = Account::factory()->for($this->user)->creditCard()->create();
    $other = Account::factory()->for($this->user)->create();
    $second = linkFor(BankConnection::factory()->for($this->user)->create(), 'checking');

    Livewire::actingAs($this->user)->test(BankConnections::class)
        // The same bank of someone else in the family: the first account is still fed by its own.
        ->call('link', $second->id, (string) $other->id)
        ->assertSet('moveOffer', null)
        ->call('link', $this->link->id, (string) $card->id)
        ->assertSet('moveOffer', null)
        ->assertSee('exclua lá antes de sincronizar');
});

it('keeps the full re-read of an account linked while a sync was running', function () {
    $right = Account::factory()->for($this->user)->create();

    // The person switches the account while the job is writing to the first one.
    ImportBatch::created(function () use ($right): void {
        BankAccountLink::query()->whereKey($this->link->id)->update(['account_id' => $right->id, 'synced_through' => null]);
    });
    $this->sync->sync($this->connection);
    ImportBatch::flushEventListeners();

    expect($this->link->fresh()->synced_through)->toBeNull();
});
