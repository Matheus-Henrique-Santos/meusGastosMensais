<?php

namespace App\Finance;

use App\Enums\TransactionType;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * What the user filled in, before it becomes one transaction (or two, for a transfer).
 * The amount is always positive here; the Ledger decides the sign.
 */
final readonly class Entry
{
    public function __construct(
        public TransactionType $type,
        public Money $amount,
        public CarbonImmutable $occurredOn,
        public string $description,
        public int $accountId,
        public ?int $categoryId = null,
        public bool $paid = true,
        public ?int $toAccountId = null,
        /** Transfers into a credit card: the invoice being paid (null picks one). */
        public ?int $invoiceId = null,
        /** New entries from a form: the same key, sent again, returns the first entry. */
        public ?string $submissionKey = null,
    ) {}
}
