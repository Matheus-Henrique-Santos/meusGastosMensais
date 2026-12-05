<?php

use App\Import\CsvMapping;
use App\Import\CsvParser;
use App\Import\StatementLine;
use App\Import\StatementParseError;

function csvFixture(string $name): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/statements/{$name}"));
}

/**
 * @param  list<StatementLine>  $lines
 * @return list<array{string, int, string}>
 */
function csvLines(array $lines): array
{
    return array_map(fn (StatementLine $line) => [$line->date->toDateString(), $line->amount->cents, $line->description], $lines);
}

it('reads a Brazilian export: semicolons, Windows-1252 and "-1.234,56" amounts', function () {
    $lines = (new CsvParser)->parse(csvFixture('extrato-latin1.csv'), new CsvMapping(date: 0, description: 1, amount: 2));

    expect(csvLines($lines))->toBe([
        ['2026-12-01', -123456, 'Supermercado Bom Preço'],
        ['2026-12-02', 80000, 'Pix recebido'],
        ['2026-12-03', -1250, 'Café'],
        ['2026-12-03', -1250, 'Café'],
    ]);
});

it('reads comma separated files with quoted fields, ISO dates and amounts in parentheses', function () {
    $lines = (new CsvParser)->parse(csvFixture('extrato-ponto.csv'), new CsvMapping(date: 0, description: 1, amount: 2));

    expect(csvLines($lines))->toBe([
        ['2026-12-01', -3590, 'Farmácia, unidade centro'],
        ['2026-12-02', -1000, 'Estorno'],
    ]);
});

it('detects the delimiter and shows the raw rows for mapping', function () {
    $parser = new CsvParser;

    expect($parser->detectDelimiter(csvFixture('extrato-latin1.csv')))->toBe(';')
        ->and($parser->detectDelimiter(csvFixture('extrato-ponto.csv')))->toBe(',')
        ->and($parser->rows(csvFixture('extrato-latin1.csv'), limit: 2))->toBe([
            ['Data', 'Histórico', 'Valor', 'Saldo'],
            ['01/12/2026', 'Supermercado Bom Preço', '-1.234,56', '0,00'],
        ]);
});

it('reads files without a header row', function () {
    $lines = (new CsvParser)->parse("05/12/2026;Padaria;-8,00\n", new CsvMapping(date: 0, description: 1, amount: 2, hasHeader: false));

    expect(csvLines($lines))->toBe([['2026-12-05', -800, 'Padaria']]);
});

it('points at the line and column that could not be read', function (string $content, string $message) {
    expect(fn () => (new CsvParser)->parse($content, new CsvMapping(date: 0, description: 1, amount: 2)))
        ->toThrow(StatementParseError::class, $message);
})->with([
    'only a header' => ["Data;Descrição;Valor\n", 'Nenhum lançamento'],
    'bad date' => ["Data;Descrição;Valor\n01/12/2026;A;1,00\n31/02/2026;B;2,00\n", 'Linha 3: data inválida "31/02/2026"'],
    'bad amount' => ["Data;Descrição;Valor\n01/12/2026;A;um real\n", 'Linha 2: valor inválido "um real"'],
    'missing column' => ["Data;Descrição;Valor\n01/12/2026;A\n", 'Linha 2: a coluna de valor não existe'],
]);

it('understands the usual ways of writing a negative amount', function (string $input, ?int $cents) {
    expect(CsvParser::amount($input)?->cents)->toBe($cents);
})->with([
    ['-1.234,56', -123456],
    ['R$ -80,00', -8000],
    ['(80,00)', -8000],
    ['80,00-', -8000],
    ['1234.56', 123456],
    ['abc', null],
]);
