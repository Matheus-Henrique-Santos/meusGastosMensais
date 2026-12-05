<?php

namespace App\Banking;

use App\Import\StatementLine;
use App\Models\BankConnection;
use Carbon\CarbonImmutable;

/**
 * What the app needs from an account aggregator (an Open Finance provider or a
 * screen-scraping service): the accounts behind a connection and their movements.
 * Drivers translate the provider's API into these shapes and never write anything
 * themselves; SyncBankConnection does the writing through the statement importer,
 * so aggregated data gets the same dedupe and categorisation as an OFX file.
 */
interface BankAggregator
{
    /**
     * Opens a connection for the person and returns the provider's id for it. Real
     * providers do this through their own consent widget and hand the id back.
     */
    public function connect(string $reference): string;

    /**
     * @return list<ExternalAccount>
     *
     * @throws ProviderUnavailable
     */
    public function accounts(BankConnection $connection): array;

    /**
     * Movements of one external account on or after $since, signed the way the bank
     * shows them. Every line carries the provider's stable id as externalId.
     *
     * @return list<StatementLine>
     *
     * @throws ProviderUnavailable
     */
    public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array;
}
