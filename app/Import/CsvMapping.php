<?php

namespace App\Import;

/**
 * Which column holds what. Columns are zero-based; the delimiter is detected when null.
 */
final readonly class CsvMapping
{
    public function __construct(
        public int $date,
        public int $description,
        public int $amount,
        public bool $hasHeader = true,
        public ?string $delimiter = null,
    ) {}
}
