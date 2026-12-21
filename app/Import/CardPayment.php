<?php

namespace App\Import;

/**
 * What a statement line paid: the card and, when the amount is exactly what one of its
 * invoices owed, that invoice (null leaves the choice to the ledger: the oldest one owing).
 */
final readonly class CardPayment
{
    public function __construct(
        public int $cardId,
        public ?int $invoiceId = null,
    ) {}
}
