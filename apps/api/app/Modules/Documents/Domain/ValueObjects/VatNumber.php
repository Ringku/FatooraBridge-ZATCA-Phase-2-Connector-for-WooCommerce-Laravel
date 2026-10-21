<?php

namespace App\Modules\Documents\Domain\ValueObjects;

use InvalidArgumentException;
use Stringable;

/**
 * Saudi VAT registration number. The format check comes from configuration
 * (fatoora.validation.vat_number_pattern) because it is a ZATCA rule that is still
 * REQUIRES OFFICIAL ZATCA VERIFICATION (register item Z-XML-06).
 */
final readonly class VatNumber implements Stringable
{
    public string $value;

    public function __construct(string $value)
    {
        $value = preg_replace('/\s+/', '', $value) ?? '';
        if (! self::matches($value)) {
            throw new InvalidArgumentException('The VAT number format is not valid.');
        }

        $this->value = $value;
    }

    public static function matches(string $value): bool
    {
        return preg_match((string) config('fatoora.validation.vat_number_pattern'), $value) === 1;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
