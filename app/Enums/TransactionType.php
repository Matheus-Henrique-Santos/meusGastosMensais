<?php

namespace App\Enums;

/**
 * Amounts are stored signed: income and the receiving leg of a transfer are
 * positive, expenses and the sending leg negative. A balance is then a plain SUM.
 */
enum TransactionType: string
{
    case Income = 'income';
    case Expense = 'expense';
    case Transfer = 'transfer';

    public function label(): string
    {
        return match ($this) {
            self::Income => 'Receita',
            self::Expense => 'Despesa',
            self::Transfer => 'Transferência',
        };
    }

    /**
     * The category kind a transaction of this type accepts; transfers take none.
     */
    public function categoryKind(): ?CategoryKind
    {
        return match ($this) {
            self::Income => CategoryKind::Income,
            self::Expense => CategoryKind::Expense,
            self::Transfer => null,
        };
    }
}
