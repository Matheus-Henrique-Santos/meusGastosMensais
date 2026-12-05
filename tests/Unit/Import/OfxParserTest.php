<?php

use App\Import\OfxParser;
use App\Import\StatementLine;
use App\Import\StatementParseError;

function ofxFixture(string $name): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/statements/{$name}"));
}

/**
 * @param  list<StatementLine>  $lines
 * @return list<array{string, int, string, string|null}>
 */
function ofxLines(array $lines): array
{
    return array_map(fn (StatementLine $line) => [$line->date->toDateString(), $line->amount->cents, $line->description, $line->externalId], $lines);
}

it('reads an SGML statement in Windows-1252, the format most Brazilian banks export', function () {
    expect(ofxLines((new OfxParser)->parse(ofxFixture('extrato-sgml.ofx'))))->toBe([
        ['2026-11-05', 500000, 'SALARIO EMPRESA FICTICIA', '202611050001'],
        ['2026-11-10', -180000, 'PIX ENVIADO ALUGUEL', '202611100002'],
        ['2026-11-12', -8990, 'COMPRA CARTÃO PADARIA SÃO JOÃO', '202611120003'],
    ]);
});

it('reads an XML statement, decoding entities and falling back to NAME', function () {
    expect(ofxLines((new OfxParser)->parse(ofxFixture('extrato-xml.ofx'))))->toBe([
        ['2026-12-01', -4556, 'Mercado & Cia', 'A-1'],
        ['2026-12-03', 12000, 'Reembolso', 'A-2'],
    ]);
});

it('tells an OFX file apart from anything else', function () {
    expect(OfxParser::looksLikeOfx(ofxFixture('extrato-sgml.ofx')))->toBeTrue()
        ->and(OfxParser::looksLikeOfx(ofxFixture('extrato-xml.ofx')))->toBeTrue()
        ->and(OfxParser::looksLikeOfx(ofxFixture('extrato-latin1.csv')))->toBeFalse();
});

it('rejects malformed files with a message that points at the problem', function (string $content, string $message) {
    expect(fn () => (new OfxParser)->parse($content))->toThrow(StatementParseError::class, $message);
})->with([
    'not OFX' => ['Data;Valor', 'não parece um extrato OFX'],
    'no transactions' => ['<OFX><BANKTRANLIST></BANKTRANLIST></OFX>', 'Nenhum lançamento'],
    'bad date' => ["<OFX><STMTTRN><DTPOSTED>20261341<TRNAMT>-1.00</STMTTRN></OFX>", 'Lançamento 1: a data'],
    'missing amount' => ["<OFX><STMTTRN><DTPOSTED>20261201</STMTTRN><STMTTRN><DTPOSTED>20261201<TRNAMT>abc</STMTTRN></OFX>", 'Lançamento 1: o valor'],
]);

it('reads OFX amounts with either decimal mark and rounds extra decimals', function (string $input, ?int $cents) {
    expect(OfxParser::amount($input)?->cents)->toBe($cents);
})->with([
    ['-1800.00', -180000],
    ['+12.5', 1250],
    ['-89,9', -8990],
    ['10', 1000],
    ['0.005', 1],
    ['1.234,56', null],
    ['', null],
]);
