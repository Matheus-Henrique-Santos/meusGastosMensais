<?php

namespace App\Import;

use RuntimeException;

/**
 * The file could not be read as a statement. Messages are user facing and point at
 * the line that failed, so the person can fix the file or pick another one.
 */
final class StatementParseError extends RuntimeException
{
    public static function notOfx(): self
    {
        return new self('O arquivo não parece um extrato OFX: a seção <OFX> não foi encontrada.');
    }

    public static function empty(): self
    {
        return new self('Nenhum lançamento foi encontrado no arquivo.');
    }

    public static function tooManyLines(int $max): self
    {
        return new self("O arquivo tem mais de {$max} lançamentos. Divida o extrato em períodos menores.");
    }

    public static function invalidLine(int $line, string $problem): self
    {
        return new self("Lançamento {$line}: {$problem}.");
    }

    public static function unreadable(string $reason): self
    {
        return new self('O serviço de extratos não conseguiu ler o arquivo: '.rtrim($reason, '.').'.');
    }

    public static function serviceUnavailable(): self
    {
        return new self('O serviço de extratos está indisponível agora. Tente de novo em alguns minutos.');
    }

    public static function missingColumn(int $line, string $column): self
    {
        return new self("Linha {$line}: a coluna de {$column} não existe.");
    }
}
