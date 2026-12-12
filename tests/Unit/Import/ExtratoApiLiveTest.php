<?php

use App\Import\ExtratoApiStatementReader;
use App\Import\LocalStatementReader;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Import\StatementParseError;
use App\Models\Account;

// Runs against a real extrato-api (EXTRATO_LIVE_URL, EXTRATO_LIVE_KEY; not the app's
// EXTRATO_API_* from .env, so a normal test run never calls a service). The service's
// CI starts it with ./dev.sh up and runs this group from a checkout of this repo.

beforeEach(function () {
    $url = getenv('EXTRATO_LIVE_URL');

    if (! is_string($url) || $url === '') {
        $this->markTestSkipped('EXTRATO_LIVE_URL não definido: teste contra o extrato-api real.');
    }

    $key = getenv('EXTRATO_LIVE_KEY');

    config([
        'imports.extrato_api.url' => rtrim($url, '/'),
        'imports.extrato_api.key' => is_string($key) && $key !== '' ? $key : 'ex_dev_matheus_123',
        'imports.extrato_api.fallback' => false,
    ]);

    // A fresh account id per run, so every run starts from an empty account_ref.
    $this->account = (new Account)->forceFill(['id' => random_int(1_000_000, 2_000_000_000)]);
    $this->reader = app(ExtratoApiStatementReader::class);
});

// Same dates, cents and bank ids as the local parser; descriptions may differ (the
// service joins NAME and MEMO), which does not change the import keys of lines with a FITID.
function liveSummary(array $lines): array
{
    return collect($lines)
        ->map(fn (StatementLine $line) => [$line->date->toDateString(), $line->amount->cents, $line->externalId])
        ->sortBy(fn (array $row) => implode('|', $row))
        ->values()
        ->all();
}

it('reads OFX files like the local parser does', function (string $content) {
    $remote = $this->reader->ofx($this->account, $content);
    $local = app(LocalStatementReader::class)->ofx($this->account, $content);

    expect(liveSummary($remote))->toBe(liveSummary($local))
        ->and(collect(StatementImporter::keys($remote))->sort()->values()->all())
        ->toBe(collect(StatementImporter::keys($local))->sort()->values()->all());

    // Preview and confirmation send the same file: same import, same lines.
    expect(liveSummary($this->reader->ofx($this->account, $content)))->toBe(liveSummary($remote));
})->with([
    'OFX 1.x SGML (latin-1)' => fn () => (string) file_get_contents(base_path('tests/Fixtures/statements/extrato-sgml.ofx')),
    // Without SIGNONMSGSRSV1, as some exporters write it.
    'OFX 2.x XML sem SIGNON' => fn () => str_replace('-45.555', '-45.55', (string) file_get_contents(base_path('tests/Fixtures/statements/extrato-xml.ofx'))),
])->group('extrato-live');

it('refuses a fraction of a cent that the local parser would round', function () {
    $content = (string) file_get_contents(base_path('tests/Fixtures/statements/extrato-xml.ofx'));

    expect(app(LocalStatementReader::class)->ofx($this->account, $content)[0]->amount->cents)->toBe(-4556)
        ->and(fn () => $this->reader->ofx($this->account, $content))
        ->toThrow(StatementParseError::class, 'Lançamento 1:');
})->group('extrato-live');

it('turns an unreadable file into a parse error, not an outage', function () {
    try {
        $this->reader->ofx($this->account, "OFXHEADER:100\n<OFX><BANKMSGSRSV1>quebrado");
        $this->fail('o arquivo quebrado foi aceito');
    } catch (StatementParseError $error) {
        expect($error->getMessage())->not->toBe(StatementParseError::serviceUnavailable()->getMessage());
    }
})->group('extrato-live');
