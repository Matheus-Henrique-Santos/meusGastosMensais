<?php

use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\InvalidEntry;
use App\Import\CsvMapping;
use App\Import\CsvParser;
use App\Import\OfxParser;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Import\StatementParseError;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['opening_balance' => Money::parse('100,00')]);
    $this->importer = app(StatementImporter::class);
    $this->ofx = (new OfxParser)->parse((string) file_get_contents(base_path('tests/Fixtures/statements/extrato-sgml.ofx')));
});

function statementLine(string $date, string $amount, string $description, ?string $id = null): StatementLine
{
    return new StatementLine(CarbonImmutable::parse($date), Money::parse($amount), $description, $id);
}

it('imports statement lines as paid income and expenses of the account', function () {
    $batch = $this->importer->import($this->user, $this->account, $this->ofx, 'extrato.ofx', 'ofx');

    expect($batch->only('filename', 'format', 'lines_count', 'imported_count', 'skipped_count'))
        ->toBe(['filename' => 'extrato.ofx', 'format' => 'ofx', 'lines_count' => 3, 'imported_count' => 3, 'skipped_count' => 0]);

    $rows = Transaction::query()->orderBy('occurred_on')->get();

    expect($rows->map(fn (Transaction $t) => [$t->type, $t->amount->cents, $t->paid, $t->import_batch_id])->all())->toBe([
        [TransactionType::Income, 500000, true, $batch->id],
        [TransactionType::Expense, -180000, true, $batch->id],
        [TransactionType::Expense, -8990, true, $batch->id],
    ])
        ->and(app(AccountBalances::class)->for($this->user)[$this->account->id]->format())->toBe('R$ 3.210,10');
});

it('never imports the same file twice', function () {
    $this->importer->import($this->user, $this->account, $this->ofx, 'extrato.ofx', 'ofx');
    $again = $this->importer->import($this->user, $this->account, $this->ofx, 'extrato.ofx', 'ofx');

    expect($again->imported_count)->toBe(0)
        ->and($again->skipped_count)->toBe(3)
        ->and(Transaction::query()->count())->toBe(3);
});

it('flags duplicates in the preview before anything is written', function () {
    $this->importer->import($this->user, $this->account, array_slice($this->ofx, 0, 2), 'parte.ofx', 'ofx');

    $preview = $this->importer->preview($this->account, $this->ofx);

    expect(array_map(fn ($row) => $row->duplicate, $preview))->toBe([true, true, false])
        ->and(Transaction::query()->count())->toBe(2);
});

it('dedupes files without ids by date, amount and description, ignoring case and accents', function () {
    $this->importer->import($this->user, $this->account, [statementLine('2026-12-03', '-12,50', 'Café  da manhã')], 'a.csv', 'csv');

    $batch = $this->importer->import($this->user, $this->account, [
        statementLine('2026-12-03', '-12,50', 'CAFE DA MANHA'),
        statementLine('2026-12-03', '-12,50', 'Café da manhã'),
        statementLine('2026-12-04', '-12,50', 'Café da manhã'),
    ], 'b.csv', 'csv');

    // The first line matches what is already there; the second is a genuine second
    // coffee on the same day, which the earlier file did not have.
    expect([$batch->imported_count, $batch->skipped_count])->toBe([2, 1])
        ->and(Transaction::query()->count())->toBe(3);
});

it('keeps identical lines of one file, but only once when the file comes back', function () {
    $csv = (new CsvParser)->parse((string) file_get_contents(base_path('tests/Fixtures/statements/extrato-latin1.csv')), new CsvMapping(0, 1, 2));

    $first = $this->importer->import($this->user, $this->account, $csv, 'extrato.csv', 'csv');
    $second = $this->importer->import($this->user, $this->account, $csv, 'extrato.csv', 'csv');

    expect([$first->imported_count, $second->imported_count, Transaction::query()->where('description', 'Café')->count()])->toBe([4, 0, 2]);
});

it('scopes duplicates to the account', function () {
    $other = Account::factory()->for($this->user)->create();

    $this->importer->import($this->user, $this->account, $this->ofx, 'extrato.ofx', 'ofx');
    $batch = $this->importer->import($this->user, $other, $this->ofx, 'extrato.ofx', 'ofx');

    expect($batch->imported_count)->toBe(3);
});

it('skips zero amount lines', function () {
    $batch = $this->importer->import($this->user, $this->account, [statementLine('2026-12-01', '0,00', 'Tarifa isenta'), statementLine('2026-12-01', '-1,00', 'Tarifa')], 'a.csv', 'csv');

    expect([$batch->imported_count, $batch->skipped_count])->toBe([1, 1]);
});

it('refuses accounts that are archived or belong to someone else, writing nothing', function (string $case) {
    $account = $case === 'archived'
        ? Account::factory()->for($this->user)->archived()->create()
        : Account::factory()->create();

    expect(fn () => $this->importer->import($this->user, $account, $this->ofx, 'extrato.ofx', 'ofx'))->toThrow(InvalidEntry::class);

    expect(Transaction::query()->count())->toBe(0)
        ->and($this->user->importBatches()->count())->toBe(0);
})->with(['archived', 'someone else']);

it('refuses oversized files', function () {
    $lines = array_fill(0, StatementImporter::MAX_LINES + 1, statementLine('2026-12-01', '-1,00', 'x'));

    expect(fn () => $this->importer->preview($this->account, $lines))->toThrow(StatementParseError::class, 'mais de 2000');
});
