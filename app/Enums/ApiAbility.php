<?php

namespace App\Enums;

/**
 * What an API token may do. Tokens always list their abilities explicitly; the "*"
 * wildcard is never issued.
 */
enum ApiAbility: string
{
    case AccountsRead = 'accounts:read';
    case TransactionsRead = 'transactions:read';
    case TransactionsWrite = 'transactions:write';
    case BudgetsRead = 'budgets:read';

    public function label(): string
    {
        return match ($this) {
            self::AccountsRead => 'Ler contas e saldos',
            self::TransactionsRead => 'Ler lançamentos e categorias',
            self::TransactionsWrite => 'Criar lançamentos',
            self::BudgetsRead => 'Ler orçamentos',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $ability): string => $ability->value, self::cases());
    }
}
