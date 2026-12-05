<?php

namespace App\Banking;

use InvalidArgumentException;

class UnknownProvider extends InvalidArgumentException
{
    public static function named(string $provider): self
    {
        return new self("Unknown bank aggregator [{$provider}].");
    }
}
