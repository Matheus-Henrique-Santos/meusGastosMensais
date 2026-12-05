<?php

namespace App\Enums;

enum CategoryKind: string
{
    case Expense = 'expense';
    case Income = 'income';

    public function label(): string
    {
        return match ($this) {
            self::Expense => 'Despesa',
            self::Income => 'Receita',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::Expense => 'Despesas',
            self::Income => 'Receitas',
        };
    }
}
