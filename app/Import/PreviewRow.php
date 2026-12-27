<?php

namespace App\Import;

use App\Models\Transaction;

final readonly class PreviewRow
{
    public function __construct(
        public StatementLine $line,
        public string $key,
        public bool $duplicate,
        public ?int $categoryId = null,
        /** Skipped because the person deleted this entry after an earlier import. */
        public bool $dismissed = false,
        /** The invoice payment, already recorded by the person, that this line confirms. */
        public ?int $recordedId = null,
        /** The card invoice this line paid: written as a transfer, not an expense. */
        public ?CardPayment $payment = null,
        /**
         * The other side this payment becomes one transfer with, when confirmed: on a card, the
         * expense of a bank account; on a bank account, the payment already in the card's statement.
         */
        public ?Transaction $joins = null,
    ) {}
}
