<?php

namespace App\Banking;

/**
 * An account as the provider describes it, before the person links it to one of theirs.
 */
final readonly class ExternalAccount
{
    public function __construct(
        public string $id,
        public string $name,
        public string $mask,
    ) {}
}
