<?php

namespace App\Modules\Documents\Domain\ValueObjects;

use InvalidArgumentException;
use Stringable;

/**
 * ISO 4217 alphabetic currency code.
 */
final readonly class CurrencyCode implements Stringable
{
    public const SAR = 'SAR';

    public string $value;

    public function __construct(string $value)
    {
        $value = strtoupper(trim($value));
        if (preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            throw new InvalidArgumentException("'{$value}' is not an ISO 4217 currency code.");
        }

        $this->value = $value;
    }

    public function isSar(): bool
    {
        return $this->value === self::SAR;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
