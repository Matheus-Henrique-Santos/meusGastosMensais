<?php

namespace App\Credit;

/**
 * How the loan is paid back: equal installments (Price) or a fixed share of the
 * principal each month, with installments that shrink (SAC).
 */
enum LoanMethod: string
{
    case Price = 'PRICE';
    case Sac = 'SAC';

    public function label(): string
    {
        return match ($this) {
            self::Price => 'Price (parcelas iguais)',
            self::Sac => 'SAC (parcelas decrescentes)',
        };
    }
}
