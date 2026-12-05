<?php

namespace App\Import;

final readonly class PreviewRow
{
    public function __construct(
        public StatementLine $line,
        public string $key,
        public bool $duplicate,
        public ?int $categoryId = null,
    ) {}
}
