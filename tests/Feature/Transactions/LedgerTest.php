<?php

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\Ledger;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create(['name' => 'Corrente', 'opening_balance' => Money::parse('1.000,00')]);
    $this->savings = Account::factory()->for($this->user)->create(['name' => 'Poupança', 'opening_balance' => Money::zero()]);
    $this->salary = Category::factory()->for($this->user)->income()->create(['name' => 'Salário']);
    $this->groceries = Category::factory()->for($this->user)->create(['name' => 'Mercado', 'kind' => CategoryKind::Expense]);
    $this->ledger = app(Ledger::class);
});

function entry(TransactionType $type, string $amount, int $accountId, array $overrides = []): Entry
{
    return new Entry(...array_merge([
        'type' => $type,
        'amount' => Money::parse($amount),
        'occurredOn' => CarbonImmutable::parse('2026-12-05'),
        'description' => 'Lançamento',
        'accountId' => $accountId,
    ], $overrides));
}

function balanceOf(Account $account): string
{
    return app(AccountBalances::class)->for($account->user)[$account->id]->format();
}

it('stores income as positive and expenses as negative cents', function () {
    $income = $this->ledger->save($this->user, entry(TransactionType::Income, '3.500,00', $this->checking->id, ['categoryId' => $this->salary->id]));
    $expense = $this->ledger->save($this->user, entry(TransactionType::Expense, '250,40', $this->checking->id, ['categoryId' => $this->groceries->id]));

    expect($income->amount->cents)->toBe(350000)
        ->and($expense->amount->cents)->toBe(-25040)
        ->and($expense->category_id)->toBe($this->groceries->id)
        ->and($expense->user_id)->toBe($this->user->id);
});

it('derives the balance from the opening balance and the paid transactions only', function () {
    $this->ledger->save($this->user, entry(TransactionType::Income, '3.500,00', $this->checking->id));
    $this->ledger->save($this->user, entry(TransactionType::Expense, '250,40', $this->checking->id));
    $this->ledger->save($this->user, entry(TransactionType::Expense, '999,99', $this->checking->id, ['paid' => false]));
    $this->ledger->save($this->user, entry(TransactionType::Transfer, '1.000,00', $this->checking->id, ['toAccountId' => $this->savings->id]));

    expect(balanceOf($this->checking))->toBe('R$ 3.249,60')
        ->and(balanceOf($this->savings))->toBe('R$ 1.000,00');
});

it('computes every balance in a single query', function () {
    Account::factory()->for($this->user)->count(5)->create();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    $balances = app(AccountBalances::class)->for($this->user);

    expect($balances)->toHaveCount(7)->and($queries)->toBe(1);
});

it('writes a transfer as two legs sharing one id and no category', function () {
    $out = $this->ledger->save($this->user, entry(TransactionType::Transfer, '200,00', $this->checking->id, ['toAccountId' => $this->savings->id, 'categoryId' => $this->groceries->id]));

    $legs = Transaction::query()->where('transfer_id', $out->transfer_id)->orderBy('amount')->get();

    expect($legs)->toHaveCount(2)
        ->and($legs->pluck('account_id')->all())->toBe([$this->checking->id, $this->savings->id])
        ->and($legs->map(fn ($leg) => $leg->amount->cents)->all())->toBe([-20000, 20000])
        ->and($legs->pluck('category_id')->filter()->all())->toBe([])
        ->and($out->is($legs->first()))->toBeTrue();
});

it('writes nothing when the second leg of a transfer fails', function () {
    Event::listen('eloquent.creating: '.Transaction::class, function (Transaction $transaction) {
        if (! $transaction->amount->isNegative()) {
            throw new RuntimeException('disk full');
        }
    });

    expect(fn () => $this->ledger->save($this->user, entry(TransactionType::Transfer, '200,00', $this->checking->id, ['toAccountId' => $this->savings->id])))
        ->toThrow(RuntimeException::class);

    expect(Transaction::count())->toBe(0);
});

it('edits both legs of a transfer together', function () {
    $out = $this->ledger->save($this->user, entry(TransactionType::Transfer, '200,00', $this->checking->id, ['toAccountId' => $this->savings->id]));
    $wallet = Account::factory()->for($this->user)->create(['name' => 'Carteira']);

    $this->ledger->save($this->user, entry(TransactionType::Transfer, '50,00', $this->checking->id, ['toAccountId' => $wallet->id, 'description' => 'Saque']), $out);

    [$newOut, $newIn] = $this->ledger->legs($out);

    expect(Transaction::count())->toBe(2)
        ->and($newOut->id)->toBe($out->id)
        ->and($newIn->account_id)->toBe($wallet->id)
        ->and($newIn->amount->cents)->toBe(5000)
        ->and($newIn->description)->toBe('Saque')
        ->and(balanceOf($this->savings))->toBe('R$ 0,00');
});

it('deletes and settles both legs of a transfer together', function () {
    $out = $this->ledger->save($this->user, entry(TransactionType::Transfer, '200,00', $this->checking->id, ['toAccountId' => $this->savings->id]));

    $this->ledger->setPaid($out, false);
    expect(Transaction::query()->where('paid', false)->count())->toBe(2);

    $this->ledger->delete($out);
    expect(Transaction::count())->toBe(0);
});

it('enforces the ledger rules', function (Closure $makeEntry, string $field) {
    $foreignAccount = Account::factory()->create();
    $foreignCategory = Category::factory()->create();
    $archived = Account::factory()->for($this->user)->archived()->create();

    try {
        $this->ledger->save($this->user, $makeEntry($this, $foreignAccount, $foreignCategory, $archived));
        $this->fail('The entry was accepted.');
    } catch (InvalidEntry $e) {
        expect($e->field)->toBe($field);
    }

    expect(Transaction::count())->toBe(0);
})->with([
    'expense in an income category' => [fn ($t) => entry(TransactionType::Expense, '10,00', $t->checking->id, ['categoryId' => $t->salary->id]), 'categoryId'],
    'income in an expense category' => [fn ($t) => entry(TransactionType::Income, '10,00', $t->checking->id, ['categoryId' => $t->groceries->id]), 'categoryId'],
    'zero amount' => [fn ($t) => entry(TransactionType::Expense, '0', $t->checking->id), 'amount'],
    'negative amount' => [fn ($t) => entry(TransactionType::Expense, '-10,00', $t->checking->id), 'amount'],
    'account of another user' => [fn ($t, $account) => entry(TransactionType::Expense, '10,00', $account->id), 'accountId'],
    'category of another user' => [fn ($t, $a, $category) => entry(TransactionType::Expense, '10,00', $t->checking->id, ['categoryId' => $category->id]), 'categoryId'],
    'archived account' => [fn ($t, $a, $c, $archived) => entry(TransactionType::Expense, '10,00', $archived->id), 'accountId'],
    'transfer to the same account' => [fn ($t) => entry(TransactionType::Transfer, '10,00', $t->checking->id, ['toAccountId' => $t->checking->id]), 'toAccountId'],
    'transfer without destination' => [fn ($t) => entry(TransactionType::Transfer, '10,00', $t->checking->id), 'toAccountId'],
    'transfer to another user' => [fn ($t, $account) => entry(TransactionType::Transfer, '10,00', $t->checking->id, ['toAccountId' => $account->id]), 'toAccountId'],
]);

it('keeps editing a transaction that lives in an account archived later', function () {
    $expense = $this->ledger->save($this->user, entry(TransactionType::Expense, '10,00', $this->checking->id));
    $this->checking->forceFill(['archived_at' => now()])->save();

    $this->ledger->save($this->user, entry(TransactionType::Expense, '12,00', $this->checking->id), $expense);

    expect($expense->fresh()->amount->cents)->toBe(-1200);
});

it('does not turn a transfer into income or the other way round', function () {
    $expense = $this->ledger->save($this->user, entry(TransactionType::Expense, '10,00', $this->checking->id));

    expect(fn () => $this->ledger->save($this->user, entry(TransactionType::Transfer, '10,00', $this->checking->id, ['toAccountId' => $this->savings->id]), $expense))
        ->toThrow(InvalidEntry::class);

    $income = $this->ledger->save($this->user, entry(TransactionType::Income, '10,00', $this->checking->id), $expense);

    expect($income->type)->toBe(TransactionType::Income)->and($income->amount->cents)->toBe(1000);
});

it('caps one entry so a balance can never leave the range money can hold', function () {
    $user = User::factory()->create();
    $account = Account::factory()->for($user)->create();
    $ledger = app(Ledger::class);

    $ledger->save($user, new Entry(TransactionType::Expense, Money::fromCents(Ledger::MAX_ENTRY_CENTS), CarbonImmutable::today(), 'Teto', $account->id));

    expect(fn () => $ledger->save($user, new Entry(TransactionType::Expense, Money::fromCents(Ledger::MAX_ENTRY_CENTS + 1), CarbonImmutable::today(), 'Acima', $account->id)))
        ->toThrow(InvalidEntry::class, 'O valor máximo por lançamento é R$ 999.999.999,99.');
});
