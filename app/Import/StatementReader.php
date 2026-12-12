<?php

namespace App\Import;

use App\Models\Account;

/**
 * Reads the lines of an OFX statement for an account. Which implementation runs is
 * chosen by config('imports.driver'): LocalStatementReader or ExtratoApiStatementReader.
 * Deduplication and categorisation stay in StatementImporter either way.
 */
interface StatementReader
{
    /**
     * @return list<StatementLine>
     *
     * @throws StatementParseError when the file is not a readable statement
     */
    public function ofx(Account $account, string $content): array;
}
