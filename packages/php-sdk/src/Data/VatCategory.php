<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Data;

use InvalidArgumentException;

/**
 * VAT category and rate of a line or allowance (XML Implementation Standard v1.2 §11.2.4).
 * Zero-rated, exempt and out-of-scope supplies carry the exemption reason code (VATEX-SA-…)
 * that applies; which code fits a product is a tax question for the merchant, not the SDK.
 */
final readonly class VatCategory
{
    private function __construct(
        public string $category,
        public string $rate,
        public ?string $exemptionCode = null,
        public ?string $exemptionText = null,
    ) {}

    /** Standard rate, 15% unless given. */
    public static function standard(string $rate = '15'): self
    {
        if (! is_numeric($rate) || (float) $rate <= 0) {
            throw new InvalidArgumentException('The standard rate must be above zero.');
        }

        return new self('S', $rate);
    }

    public static function zeroRated(string $exemptionCode, ?string $exemptionText = null): self
    {
        return new self('Z', '0', self::code($exemptionCode), $exemptionText);
    }

    public static function exempt(string $exemptionCode, ?string $exemptionText = null): self
    {
        return new self('E', '0', self::code($exemptionCode), $exemptionText);
    }

    public static function outOfScope(string $exemptionCode, ?string $exemptionText = null): self
    {
        return new self('O', '0', self::code($exemptionCode), $exemptionText);
    }

    /** @return array<string, string> API fields. */
    public function toArray(): array
    {
        return array_filter([
            'vat_category' => $this->category,
            'vat_rate' => $this->rate,
            'exemption_reason_code' => $this->exemptionCode,
            'exemption_reason_text' => $this->exemptionText,
        ], fn ($value) => $value !== null);
    }

    private static function code(string $code): string
    {
        if (preg_match('/^[A-Z0-9-]{1,32}$/', $code) !== 1) {
            throw new InvalidArgumentException("'{$code}' is not an exemption reason code (e.g. VATEX-SA-34-4).");
        }

        return $code;
    }
}
