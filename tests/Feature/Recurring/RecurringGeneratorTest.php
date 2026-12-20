<?php

use App\Enums\Frequency;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Finance\RecurringGenerator;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->today = CarbonImmutable::parse('2026-12-05');
    $this->travelTo($this->today->setTime(3, 10));
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create();
    $this->housing = Category::factory()->for($this->user)->create(['name' => 'Moradia']);
    $this->generator = app(RecurringGenerator::class);
});

function rent(array $attributes = []): RecurringTransaction
{
    $test = test();

    return RecurringTransaction::factory()->for($test->account)->create(array_merge([
        'user_id' => $test->user->id,
        'category_id' => $test->housing->id,
        'description' => 'Aluguel',
        'amount' => Money::parse('1.500,00'),
        'starts_on' => '2026-12-10',
    ], $attributes));
}

function occurrences(RecurringTransaction $recurring): array
{
    return Transaction::query()->where('recurring_id', $recurring->id)->orderBy('occurred_on')
        ->get()->map(fn (Transaction $t): string => $t->occurred_on->toDateString())->all();
}

it('writes pending entries for the next 30 days, signed and categorised', function () {
    $recurring = rent();

    expect($this->generator->run($this->today))->toBe(1)
        ->and(occurrences($recurring))->toBe(['2026-12-10']);

    $entry = Transaction::query()->sole();
    expect([$entry->type, $entry->amount->cents, $entry->paid, $entry->category_id, $entry->description, $entry->user_id])
        ->toBe([TransactionType::Expense, -150000, false, $this->housing->id, 'Aluguel', $this->user->id])
        ->and($recurring->fresh()->generated_through->toDateString())->toBe('2027-01-04');
});

it('is idempotent: running twice or the next day writes nothing new', function () {
    $recurring = rent(['frequency' => Frequency::Weekly, 'starts_on' => '2026-12-01']);

    $this->generator->run($this->today);
    $this->generator->run($this->today);

    expect(occurrences($recurring))->toBe(['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29']);

    expect($this->generator->run($this->today->addDays(4)))->toBe(1)
        ->and(occurrences($recurring))->toHaveCount(6);
});

it('does not bring back an occurrence the person deleted', function () {
    $recurring = rent();
    $this->generator->run($this->today);

    Transaction::query()->where('recurring_id', $recurring->id)->delete();
    $this->generator->run($this->today);

    expect(occurrences($recurring))->toBe([]);
});

it('refuses a second entry for the same recurrence and date', function () {
    $recurring = rent();
    $this->generator->run($this->today);

    $recurring->forceFill(['generated_through' => null])->save();
    expect($this->generator->run($this->today))->toBe(0);

    DB::table('transactions')->insert((array) DB::table('transactions')
        ->select(['user_id', 'account_id', 'type', 'amount', 'occurred_on', 'description', 'paid', 'recurring_id'])
        ->first());
})->throws(QueryException::class);

it('uses the last day of short months and respects the end date', function () {
    $recurring = rent(['starts_on' => '2026-10-31', 'ends_on' => '2027-03-15']);

    foreach (['2026-12-05', '2027-01-20', '2027-02-25', '2027-04-30'] as $day) {
        $this->generator->run(CarbonImmutable::parse($day));
    }

    expect(occurrences($recurring))->toBe(['2026-10-31', '2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28']);
});

it('pauses on archived accounts', function () {
    $recurring = rent();
    $this->account->forceFill(['archived_at' => now()])->save();

    expect($this->generator->run($this->today))->toBe(0)
        ->and($recurring->fresh()->generated_through)->toBeNull();
});

it('puts card bills on the right invoice', function () {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create();
    rent(['account_id' => $card->id, 'description' => 'Streaming', 'starts_on' => '2026-12-03']);

    $this->generator->run($this->today);

    expect(Transaction::query()->with('invoice')->get()->map(fn (Transaction $t): string => $t->invoice?->reference_month->format('Y-m') ?? '')->all())
        // 03/12 and 03/01 are closing days, so each goes to the following invoice.
        ->toBe(['2027-01', '2027-02']);
});

it('tells the invoice payment from other credits of a card', function () {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create();
    $income = ['account_id' => $card->id, 'type' => TransactionType::Income, 'category_id' => null];
    rent(['description' => 'Pagamento da fatura', ...$income]);
    rent(['description' => 'Cashback', ...$income]);

    $this->generator->run($this->today);

    expect(Transaction::query()->pluck('invoice_payment', 'description')->all())->toEqual(['Pagamento da fatura' => true, 'Cashback' => false]);
});

it('rewrites only upcoming pending entries when the recurrence changes', function () {
    $recurring = rent(['frequency' => Frequency::Weekly, 'starts_on' => '2026-11-20']);
    $this->generator->run($this->today);
    // 2026-11-20, 11-27, 12-04 are past; 12-11 is paid early; the rest are pending.
    Transaction::query()->where('recurring_id', $recurring->id)->whereDate('occurred_on', '2026-12-11')->update(['paid' => true]);

    $recurring->update(['amount' => Money::parse('2.000,00')]);
    $this->generator->regenerate($recurring, $this->today);

    $amounts = Transaction::query()->where('recurring_id', $recurring->id)->orderBy('occurred_on')->get()
        ->mapWithKeys(fn (Transaction $t): array => [$t->occurred_on->toDateString() => $t->amount->cents])->all();

    expect($amounts)->toBe([
        '2026-11-20' => -150000,
        '2026-11-27' => -150000,
        '2026-12-04' => -150000,
        '2026-12-11' => -150000,
        '2026-12-18' => -200000,
        '2026-12-25' => -200000,
        '2027-01-01' => -200000,
    ]);
});

it('detaches an occurrence moved to another date', function () {
    $recurring = rent();
    $this->generator->run($this->today);
    $entry = Transaction::query()->sole();

    app(Ledger::class)->save($this->user, new Entry(
        TransactionType::Expense, Money::parse('1.500,00'), CarbonImmutable::parse('2026-12-12'), 'Aluguel', $this->account->id, $this->housing->id, paid: false,
    ), $entry);

    expect($entry->fresh()->recurring_id)->toBeNull();
});

it('runs from the scheduler every day', function () {
    rent();

    $this->artisan('recurring:generate')->expectsOutputToContain('1 lançamento(s) recorrente(s) gerado(s).')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'recurring:generate'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('10 3 * * *');
});
