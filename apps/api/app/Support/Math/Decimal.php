<?php

namespace App\Support\Math;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use InvalidArgumentException;

/**
 * Strict parsing of decimal amounts received as strings. Floats are never accepted:
 * money must not pass through binary floating point.
 */
final class Decimal
{
    private const PATTERN = '/^-?\d{1,15}(\.\d+)?$/';

    public static function isValid(mixed $value, int $maxScale): bool
    {
        if (! is_string($value) && ! is_int($value)) {
            return false;
        }

        $value = (string) $value;
        if (preg_match(self::PATTERN, $value) !== 1) {
            return false;
        }

        $dot = strpos($value, '.');

        return $dot === false || strlen($value) - $dot - 1 <= $maxScale;
    }

    public static function parse(string|int $value, int $maxScale): BigDecimal
    {
        if (! self::isValid($value, $maxScale)) {
            throw new InvalidArgumentException("'{$value}' is not a decimal with at most {$maxScale} decimal places.");
        }

        try {
            return BigDecimal::of((string) $value);
        } catch (MathException $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }
    }
}
