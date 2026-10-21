<?php

namespace App\Support\Validation;

use App\Support\Math\Decimal;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates a decimal sent as a JSON string (or integer), with scale and range limits.
 */
final class DecimalString implements ValidationRule
{
    public function __construct(
        private readonly int $maxScale,
        private readonly ?string $min = null,
        private readonly ?string $max = null,
        private readonly bool $minExclusive = false,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Decimal::isValid($value, $this->maxScale)) {
            $fail("The :attribute must be a decimal string with at most {$this->maxScale} decimal places.");

            return;
        }

        $number = BigDecimal::of((string) $value);

        if ($this->min !== null) {
            $tooLow = $this->minExclusive ? ! $number->isGreaterThan($this->min) : $number->isLessThan($this->min);
            if ($tooLow) {
                $fail('The :attribute must be '.($this->minExclusive ? 'greater than ' : 'at least ').$this->min.'.');
            }
        }

        if ($this->max !== null && $number->isGreaterThan($this->max)) {
            $fail("The :attribute must not exceed {$this->max}.");
        }
    }
}
