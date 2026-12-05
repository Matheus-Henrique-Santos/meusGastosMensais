<?php

namespace App\Finance;

use DomainException;

/**
 * A rule of the ledger was broken. The field names the input that caused it, so a
 * form can show the message next to it; messages are user facing.
 */
final class InvalidEntry extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function nonPositiveAmount(): self
    {
        return new self('O valor precisa ser maior que zero.', 'amount');
    }

    public static function unknownAccount(string $field = 'accountId'): self
    {
        return new self('Escolha uma das suas contas.', $field);
    }

    public static function archivedAccount(string $field = 'accountId'): self
    {
        return new self('Esta conta está arquivada. Reative-a para lançar nela.', $field);
    }

    public static function sameAccount(): self
    {
        return new self('Escolha uma conta de destino diferente da de origem.', 'toAccountId');
    }

    public static function missingDestination(): self
    {
        return new self('Escolha a conta de destino.', 'toAccountId');
    }

    public static function unknownCategory(): self
    {
        return new self('Escolha uma das suas categorias.', 'categoryId');
    }

    public static function categoryKindMismatch(string $expected): self
    {
        return new self("Escolha uma categoria de {$expected}.", 'categoryId');
    }

    public static function typeChange(): self
    {
        return new self('Uma transferência não vira receita ou despesa: exclua e lance de novo.', 'type');
    }
}
