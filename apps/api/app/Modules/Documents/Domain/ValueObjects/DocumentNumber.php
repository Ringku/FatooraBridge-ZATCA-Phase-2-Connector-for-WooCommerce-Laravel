<?php

namespace App\Modules\Documents\Domain\ValueObjects;

use InvalidArgumentException;
use Stringable;

/**
 * The merchant's own document number (e.g. INV-1001), unique per organization and type.
 * The character set is a conservative internal rule, not a ZATCA requirement.
 */
final readonly class DocumentNumber implements Stringable
{
    public const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9\-_\/.#]{0,63}$/';

    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('A document number is 1-64 characters: letters, digits and - _ / . #, starting with a letter or digit.');
        }

        $this->value = $value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
