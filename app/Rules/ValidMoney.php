<?php

namespace App\Rules;

use App\Finance\Ledger;
use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Accepts an amount typed in Brazilian notation ("12,50", "1.234,56"). Negative
 * amounts ("-80,00") only where the field allows them, such as an opening balance.
 */
class ValidMoney implements ValidationRule
{
    public function __construct(private readonly bool $allowNegative = false) {}

    public static function signed(): self
    {
        return new self(allowNegative: true);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $money = is_string($value) ? Money::tryParse($value) : null;

        if ($money === null) {
            $fail('Informe um valor em reais, como 12,50 ou 1.234,56.');

            return;
        }

        if ($money->isNegative() && ! $this->allowNegative) {
            $fail('O valor não pode ser negativo.');

            return;
        }

        if (abs($money->cents) > Ledger::MAX_ENTRY_CENTS) {
            $fail('O valor máximo é R$ 999.999.999,99.');
        }
    }
}
