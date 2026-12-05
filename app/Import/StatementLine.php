<?php

namespace App\Import;

use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * One line of a bank statement, whatever the file format. The amount is signed the
 * way the bank shows it: negative leaves the account, positive comes in.
 */
final readonly class StatementLine
{
    public function __construct(
        public CarbonImmutable $date,
        public Money $amount,
        public string $description,
        public ?string $externalId = null,
    ) {}
}
