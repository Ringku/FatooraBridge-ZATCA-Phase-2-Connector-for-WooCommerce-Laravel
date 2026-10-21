<?php

namespace App\Modules\Documents\Domain\Calculation;

use RuntimeException;

/**
 * The input cannot produce a valid document (e.g. a discount larger than the line).
 */
final class CalculationFailed extends RuntimeException
{
    /** @param  list<array{code: string, field: string, message: string}>  $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Document amounts could not be calculated.');
    }
}
