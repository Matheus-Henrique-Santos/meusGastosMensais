<?php

use App\Import\ExtratoApiStatementReader;
use App\Import\LocalStatementReader;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Import\StatementParseError;
use App\Import\StatementReader;
use App\Livewire\Imports\ImportStatement;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

// Bodies follow extrato-api v1 (openapi.json 0.7.x): Import, TransactionList, Problem.

const EXTRATO_IMPORT_ID = '6d1c2f0a-5b7e-4c3d-9a8b-1e2f3a4b5c6d';

function extratoImport(string $status, array $overrides = []): array
{
    return array_replace([
        'id' => EXTRATO_IMPORT_ID,
        'account_ref' => 'mg-1-0123456789abcdef',
        'format' => 'ofx',
        'csv_profile_id' => null,
        'status' => $status,
        'file_sha256' => str_repeat('a', 64),
        'file_size' => 1834,
        'counts' => $status === 'done' ? ['total' => 3, 'new' => 3, 'duplicate' => 0, 'error' => 0] : ['total' => 0, 'new' => 0, 'duplicate' => 0, 'error' => 0],
        'errors' => [],
        'failure_reason' => null,
        'created_at' => '2026-12-12T13:00:00Z',
        'started_at' => $status === 'queued' ? null : '2026-12-12T13:00:01Z',
        'finished_at' => in_array($status, ['done', 'failed'], true) ? '2026-12-12T13:00:01Z' : null,
    ], $overrides);
}

function extratoTransaction(string $postedOn, int $cents, string $description, ?string $fitid, ?int $fileIndex = null): array
{
    return [
        'id' => fake()->uuid(),
        'account_ref' => 'mg-1-0123456789abcdef',
        'posted_on' => $postedOn,
        'amount_cents' => $cents,
        'description' => $description,
        'description_norm' => strtoupper($description),
        'fitid' => $fitid,
        'dedupe_hash' => str_repeat('b', 64),
        'import_id' => EXTRATO_IMPORT_ID,
        'file_index' => $fileIndex,
        'category' => null,
        'category_rule_id' => null,
    ];
}

function extratoProblem(int $status, string $code): array
{
    return ['type' => 'about:blank', 'title' => 'Erro', 'status' => $status, 'code' => $code, 'detail' => 'detalhe'];
}

function sgmlStatement(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/statements/extrato-sgml.ofx'));
}

function fakeExtrato(array $import, array $polls = [], ?array $pages = null, int $importStatus = 202): void
{
    $pages ??= [[
        'data' => [
            extratoTransaction('2026-11-05', 500000, 'SALARIO EMPRESA FICTICIA', '202611050001'),
            extratoTransaction('2026-11-10', -180000, 'PIX ENVIADO ALUGUEL', '202611100002'),
            extratoTransaction('2026-11-12', -8990, 'PADARIA COMPRA CARTÃO PADARIA SÃO JOÃO', '202611120003'),
        ],
        'next_cursor' => null,
    ]];

    $pollSequence = Http::sequence();
    foreach ($polls as $poll) {
        $pollSequence->push($poll);
    }

    // One page answers every call (preview and confirmation read the import again).
    $pageSequence = count($pages) === 1 ? Http::response($pages[0]) : Http::sequence();
    foreach (count($pages) === 1 ? [] : $pages as $page) {
        $pageSequence->push($page);
    }

    Http::fake([
        'extrato.test/v1/imports' => Http::response($import, $importStatus),
        'extrato.test/v1/imports/*' => $pollSequence,
        'extrato.test/v1/transactions*' => $pageSequence,
    ]);
}

beforeEach(function () {
    config([
        'imports.driver' => 'extrato-api',
        'imports.extrato_api.url' => 'http://extrato.test',
        'imports.extrato_api.key' => 'ex_test_key',
        'imports.extrato_api.fallback' => false,
    ]);
    Sleep::fake();

    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
});

it('picks the reader from IMPORT_DRIVER', function () {
    expect(app(StatementReader::class))->toBeInstanceOf(ExtratoApiStatementReader::class);

    config(['imports.driver' => 'local']);

    expect(app(StatementReader::class))->toBeInstanceOf(LocalStatementReader::class);
});

it('sends the file, waits for the queue and reads the lines back', function () {
    fakeExtrato(extratoImport('queued'), [extratoImport('processing'), extratoImport('done')]);

    $content = sgmlStatement();
    $sha256 = hash('sha256', $content);
    $lines = app(StatementReader::class)->ofx($this->account, $content);

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBeInstanceOf(StatementLine::class)
        ->and($lines[0]->date->toDateString())->toBe('2026-11-05')
        ->and($lines[0]->amount->cents)->toBe(500000)
        ->and($lines[0]->externalId)->toBe('202611050001')
        ->and($lines[2]->amount->cents)->toBe(-8990)
        ->and($lines[2]->description)->toBe('PADARIA COMPRA CARTÃO PADARIA SÃO JOÃO');

    $accountRef = 'mg-'.$this->account->id.'-'.substr($sha256, 0, 16);

    Http::assertSent(function (Request $request) use ($sha256, $accountRef, $content) {
        if ($request->method() !== 'POST') {
            return false;
        }

        $parts = collect($request->data())->keyBy('name');

        return $request->url() === 'http://extrato.test/v1/imports'
            && $request->isMultipart()
            && $request->hasHeader('Authorization', 'Bearer ex_test_key')
            && $request->hasHeader('Idempotency-Key', 'mg:'.$this->account->id.':'.$sha256)
            && $parts['account_ref']['contents'] === $accountRef
            && $parts['format']['contents'] === 'ofx'
            && $parts['file']['contents'] === $content;
    });
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'http://extrato.test/v1/transactions?account_ref='.urlencode($accountRef).'&limit=200');
    Http::assertSentCount(4);
});

it('uses a replayed import right away', function () {
    fakeExtrato(extratoImport('done'), importStatus: 200);

    expect(app(StatementReader::class)->ofx($this->account, sgmlStatement()))->toHaveCount(3);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/v1/imports/'));
});

it('follows the cursor across pages', function () {
    fakeExtrato(extratoImport('done'), pages: [
        ['data' => [extratoTransaction('2026-11-05', 100, 'A', 'F1'), extratoTransaction('2026-11-06', -200, 'B', null)], 'next_cursor' => 'abc'],
        ['data' => [extratoTransaction('2026-11-07', 300, 'C', 'F3')], 'next_cursor' => null],
    ]);

    $lines = app(StatementReader::class)->ofx($this->account, sgmlStatement());

    expect(array_map(fn (StatementLine $line) => $line->amount->cents, $lines))->toBe([100, -200, 300])
        ->and($lines[1]->externalId)->toBeNull();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'cursor=abc'));
});

it('puts the lines back in the order of the file', function () {
    // The service lists by date; file_index is the position in the file.
    fakeExtrato(extratoImport('done'), pages: [
        ['data' => [extratoTransaction('2026-11-01', 100, 'A', 'F1', 3), extratoTransaction('2026-11-02', 200, 'B', 'F2', 1)], 'next_cursor' => 'abc'],
        ['data' => [extratoTransaction('2026-11-03', 300, 'C', 'F3', 2)], 'next_cursor' => null],
    ]);

    $lines = app(StatementReader::class)->ofx($this->account, sgmlStatement());

    expect(array_map(fn (StatementLine $line) => $line->amount->cents, $lines))->toBe([200, 300, 100]);
});

it('keeps lines without a position, stored by an older service, after the others in date order', function () {
    fakeExtrato(extratoImport('done'), pages: [['data' => [
        extratoTransaction('2026-11-01', 100, 'A', 'F1'),
        extratoTransaction('2026-11-02', 200, 'B', 'F2', 2),
        extratoTransaction('2026-11-03', 300, 'C', 'F3'),
        extratoTransaction('2026-11-04', 400, 'D', 'F4', 1),
    ], 'next_cursor' => null]]);

    $lines = app(StatementReader::class)->ofx($this->account, sgmlStatement());

    expect(array_map(fn (StatementLine $line) => $line->amount->cents, $lines))->toBe([400, 200, 100, 300]);
});

it('treats a malformed file position as an outage', function (mixed $index) {
    $transaction = extratoTransaction('2026-11-01', 100, 'A', 'F1');
    $transaction['file_index'] = $index;
    fakeExtrato(extratoImport('done'), pages: [['data' => [$transaction], 'next_cursor' => null]]);

    expect(fn () => app(StatementReader::class)->ofx($this->account, sgmlStatement()))
        ->toThrow(StatementParseError::class, 'O serviço de extratos está indisponível agora.');
})->with([0, -1, '2', 1.5]);

it('shows why the service could not read the file', function () {
    fakeExtrato(extratoImport('failed', ['failure_reason' => 'ofx: arquivo inválido: o arquivo traz 2 contas/cartões; exporte um arquivo por conta']));

    expect(fn () => app(StatementReader::class)->ofx($this->account, sgmlStatement()))
        ->toThrow(StatementParseError::class, 'O serviço de extratos não conseguiu ler o arquivo: o arquivo traz 2 contas/cartões; exporte um arquivo por conta.');
});

it('sends the file again under a new key when the service failed for an internal reason', function () {
    Http::fake([
        'extrato.test/v1/imports' => Http::sequence()
            ->push(extratoImport('failed', ['failure_reason' => 'erro interno ao processar; envie o arquivo de novo']))
            ->push(extratoImport('done'), 202),
        'extrato.test/v1/transactions*' => Http::response(['data' => [extratoTransaction('2026-11-05', 500000, 'SALARIO', '202611050001')], 'next_cursor' => null]),
    ]);

    expect(app(StatementReader::class)->ofx($this->account, sgmlStatement()))->toHaveCount(1);

    $keys = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => $request->method() === 'POST')
        ->map(fn (Request $request) => $request->header('Idempotency-Key')[0])
        ->values();
    $base = 'mg:'.$this->account->id.':'.hash('sha256', sgmlStatement());

    expect($keys->all())->toBe([$base, $base.':r'.now()->format('YmdH')]);
});

it('treats an internal failure that repeats as an outage, not as a bad file', function () {
    config(['imports.extrato_api.fallback' => true]);
    fakeExtrato(extratoImport('failed', ['failure_reason' => 'erro interno ao processar; envie o arquivo de novo']));

    expect(app(StatementReader::class)->ofx($this->account, sgmlStatement()))->toHaveCount(3);
});

it('refuses the file when a line is invalid, like the local parser', function () {
    fakeExtrato(extratoImport('done', [
        'counts' => ['total' => 3, 'new' => 2, 'duplicate' => 0, 'error' => 1],
        'errors' => [['index' => 3, 'fitid' => 'X', 'message' => 'valor (TRNAMT) com mais de 2 casas decimais ou fora do limite: 10.005']],
    ]));

    expect(fn () => app(StatementReader::class)->ofx($this->account, sgmlStatement()))
        ->toThrow(StatementParseError::class, 'Lançamento 3: valor (TRNAMT) com mais de 2 casas decimais ou fora do limite: 10.005.');
});

it('refuses statements over the line limit', function () {
    fakeExtrato(extratoImport('done', ['counts' => ['total' => StatementImporter::MAX_LINES + 1, 'new' => 1, 'duplicate' => 0, 'error' => 0]]));

    expect(fn () => app(StatementReader::class)->ofx($this->account, sgmlStatement()))
        ->toThrow(StatementParseError::class, 'mais de '.StatementImporter::MAX_LINES.' lançamentos');
});

it('says the service is unavailable when the fallback is off', function (int $status, string $code) {
    fakeExtrato(extratoProblem($status, $code), importStatus: $status);

    expect(fn () => app(StatementReader::class)->ofx($this->account, sgmlStatement()))
        ->toThrow(StatementParseError::class, 'O serviço de extratos está indisponível agora.');
})->with([
    'down' => [503, 'unavailable'],
    'wrong key' => [401, 'unauthorized'],
    'contract drift' => [422, 'invalid_input'],
]);

it('gives up waiting after the configured time', function () {
    config(['imports.extrato_api.wait_seconds' => 1]);
    fakeExtrato(extratoImport('queued'), array_fill(0, 10, extratoImport('processing')));

    expect(fn () => app(StatementReader::class)->ofx($this->account, sgmlStatement()))
        ->toThrow(StatementParseError::class, 'O serviço de extratos está indisponível agora.');

    Http::assertSentCount(5); // POST + 4 polls of 250 ms
});

it('reads the file locally when the service is down and the fallback is on', function () {
    config(['imports.extrato_api.fallback' => true]);
    fakeExtrato(extratoProblem(503, 'unavailable'), importStatus: 503);

    $lines = app(StatementReader::class)->ofx($this->account, sgmlStatement());

    expect($lines)->toHaveCount(3)
        ->and($lines[2]->description)->toBe('COMPRA CARTÃO PADARIA SÃO JOÃO');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/v1/transactions'));
});

it('falls back without a key instead of calling the service', function () {
    config(['imports.extrato_api.fallback' => true, 'imports.extrato_api.key' => null]);
    Http::fake();

    expect(app(StatementReader::class)->ofx($this->account, sgmlStatement()))->toHaveCount(3);
    Http::assertNothingSent();
});

it('imports an OFX file through the service from the import screen', function () {
    fakeExtrato(extratoImport('done'), importStatus: 202);
    $upload = fn () => UploadedFile::fake()->createWithContent('extrato.ofx', sgmlStatement());

    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', $upload())
        ->assertSet('format', 'ofx')
        ->call('analyze')
        ->assertHasNoErrors()
        ->assertSee('PADARIA COMPRA CARTÃO PADARIA SÃO JOÃO')
        ->assertSee('3 lançamentos novos')
        ->call('confirm')
        ->assertSet('notice', '3 lançamentos importados em Corrente.');

    expect(Transaction::query()->where('account_id', $this->account->id)->count())->toBe(3);

    // Same file again: the bank ids match what is already in the account.
    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', $upload())
        ->call('analyze')
        ->assertSee('Tudo já foi importado: nenhum lançamento novo neste arquivo.');
});

it('gives lines without a FITID the local description, so switching drivers does not duplicate them', function () {
    $content = "OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>"
        .'<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261110<TRNAMT>-50.00<NAME>LOJA X<MEMO>COMPRA DEBITO</STMTTRN>'
        .'<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261110<TRNAMT>-50.00<NAME>LOJA X<MEMO>COMPRA DEBITO</STMTTRN>'
        .'<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261111<TRNAMT>-7.00<NAME>CAFE</STMTTRN>'
        .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';
    // What the service answers for that file: NAME and MEMO joined, no FITID.
    fakeExtrato(extratoImport('done'), pages: [[
        'data' => [
            extratoTransaction('2026-11-10', -5000, 'LOJA X - COMPRA DEBITO', null),
            extratoTransaction('2026-11-10', -5000, 'LOJA X - COMPRA DEBITO', null),
            extratoTransaction('2026-11-11', -700, 'CAFE', null),
        ],
        'next_cursor' => null,
    ]]);

    $remote = app(StatementReader::class)->ofx($this->account, $content);
    $local = app(LocalStatementReader::class)->ofx($this->account, $content);

    expect(array_map(fn (StatementLine $line) => $line->description, $remote))->toBe(['COMPRA DEBITO', 'COMPRA DEBITO', 'CAFE'])
        ->and(StatementImporter::keys($remote))->toBe(StatementImporter::keys($local));
});

it('keeps the bank ids of the local parser, so switching drivers does not duplicate', function () {
    fakeExtrato(extratoImport('done'));

    $remote = app(StatementReader::class)->ofx($this->account, sgmlStatement());
    $local = app(LocalStatementReader::class)->ofx($this->account, sgmlStatement());

    expect(StatementImporter::keys($remote))->toBe(StatementImporter::keys($local));
});
