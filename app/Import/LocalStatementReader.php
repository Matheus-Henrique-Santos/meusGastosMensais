<?php

namespace App\Import;

use App\Models\Account;

final class LocalStatementReader implements StatementReader
{
    public function __construct(private readonly OfxParser $parser) {}

    public function ofx(Account $account, string $content): array
    {
        return $this->parser->parse($content);
    }
}
