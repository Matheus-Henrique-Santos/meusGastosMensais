<?php

namespace App\Enums;

enum AccountType: string
{
    case Checking = 'checking';
    case Savings = 'savings';
    case Wallet = 'wallet';
    case CreditCard = 'credit_card';

    public function label(): string
    {
        return match ($this) {
            self::Checking => 'Conta corrente',
            self::Savings => 'Poupança',
            self::Wallet => 'Carteira',
            self::CreditCard => 'Cartão de crédito',
        };
    }

    /**
     * SVG path (24×24 outline) shown next to the account name.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Checking => 'M3 10l9-6 9 6M5 10v8m4-8v8m6-8v8m4-8v8M3 20h18',
            self::Savings => 'M12 3v2m0 14v2m7-9a7 7 0 11-14 0 7 7 0 0114 0zm-7-3v6m-2-4h4',
            self::Wallet => 'M3 7h15a3 3 0 013 3v7a3 3 0 01-3 3H6a3 3 0 01-3-3V7zm0 0l12-3v3m1 7h2',
            self::CreditCard => 'M3 6h18v12H3V6zm0 4h18M7 15h3',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type) => [$type->value => $type->label()])->all();
    }
}
