<?php

namespace App\Credit;

use RuntimeException;

/**
 * motor-credito refused the input. Messages are keyed by the form field they belong
 * to (principal, term, rate, method, firstDueDate), ready to show next to it.
 */
final class InvalidLoan extends RuntimeException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
