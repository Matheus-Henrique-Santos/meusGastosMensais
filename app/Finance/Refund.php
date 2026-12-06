<?php

namespace App\Finance;

use App\Models\CreditCardInvoice;
use App\Support\Money;

/**
 * What refunding an instalment purchase did: instalments cancelled before being billed,
 * and the credit for the billed ones, on the invoice that received it.
 */
final readonly class Refund
{
    public function __construct(
        public int $cancelled,
        public Money $credited,
        public ?CreditCardInvoice $invoice = null,
    ) {}

    public function changedNothing(): bool
    {
        return $this->cancelled === 0 && $this->credited->isZero();
    }
}
