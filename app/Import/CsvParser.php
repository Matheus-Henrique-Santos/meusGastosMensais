<?php

namespace App\Import;

use App\Support\Money;

/**
 * Reads a CSV export with a column mapping chosen by the person. Brazilian exports
 * usually separate fields with ";" and write amounts as "-1.234,56"; both that and
 * the "," / "-1234.56" style are understood, as are amounts in parentheses.
 */
class CsvParser
{
    private const DELIMITERS = [';', ',', "\t", '|'];

    /**
     * The raw rows, so the person can see the columns before mapping them.
     *
     * @return list<list<string>>
     */
    public function rows(string $content, ?string $delimiter = null, ?int $limit = null): array
    {
        $content = Text::toUtf8($content);
        $delimiter ??= $this->detectDelimiter($content);

        $stream = fopen('php://temp', 'r+');
        assert($stream !== false);
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];

        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $row = array_map(fn ($cell) => trim((string) $cell), $row);

            if (implode('', $row) === '') {
                continue;
            }

            $rows[] = $row;

            if ($limit !== null && count($rows) >= $limit) {
                break;
            }
        }

        fclose($stream);

        return $rows;
    }

    /**
     * The candidate that appears most in the first line wins; ";" on a tie, since a
     * Brazilian file that uses "," as the separator cannot also use it for decimals.
     */
    public function detectDelimiter(string $content): string
    {
        $first = (string) strtok($content, "\r\n");
        [$winner, $most] = [';', 0];

        foreach (self::DELIMITERS as $candidate) {
            if (($count = substr_count($first, $candidate)) > $most) {
                [$winner, $most] = [$candidate, $count];
            }
        }

        return $winner;
    }

    /**
     * @return list<StatementLine>
     */
    public function parse(string $content, CsvMapping $mapping): array
    {
        $rows = $this->rows($content, $mapping->delimiter);

        if ($mapping->hasHeader) {
            array_shift($rows);
        }

        if ($rows === []) {
            throw StatementParseError::empty();
        }

        $lines = [];

        foreach ($rows as $index => $row) {
            $number = $index + 1 + ($mapping->hasHeader ? 1 : 0);

            foreach (['data' => $mapping->date, 'descrição' => $mapping->description, 'valor' => $mapping->amount] as $name => $column) {
                if (! array_key_exists($column, $row)) {
                    throw StatementParseError::missingColumn($number, $name);
                }
            }

            $date = Text::date($row[$mapping->date]);
            $amount = self::amount($row[$mapping->amount]);

            if ($date === null) {
                throw new StatementParseError("Linha {$number}: data inválida \"{$row[$mapping->date]}\". Use dd/mm/aaaa ou aaaa-mm-dd.");
            }

            if ($amount === null) {
                throw new StatementParseError("Linha {$number}: valor inválido \"{$row[$mapping->amount]}\".");
            }

            $lines[] = new StatementLine($date, $amount, Text::description($row[$mapping->description]));
        }

        return $lines;
    }

    /**
     * "-1.234,56", "1234.56", "R$ -80,00", "(80,00)" or "80,00-".
     */
    public static function amount(string $value): ?Money
    {
        $value = trim(str_ireplace('R$', '', $value));
        $negative = false;

        if (preg_match('/^\((.*)\)$/', $value, $m) === 1 || preg_match('/^(.*)-$/', $value, $m) === 1) {
            [$value, $negative] = [trim($m[1]), true];
        }

        $money = Money::tryParse($value);

        return $money !== null && $negative ? $money->negate() : $money;
    }
}
