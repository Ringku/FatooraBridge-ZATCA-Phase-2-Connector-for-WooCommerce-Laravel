<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

use Brick\Math\BigDecimal;

/**
 * VAT breakdown for one (category, rate) pair.
 */
final readonly class TaxSubtotal
{
    public function __construct(
        public string $category,
        public BigDecimal $rate,
        public BigDecimal $taxableAmount,
        public BigDecimal $taxAmount,
        public ?string $exemptionReasonCode = null,
        public ?string $exemptionReasonText = null,
    ) {}

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'category' => $this->category,
            'rate' => (string) $this->rate,
            'taxable_amount' => (string) $this->taxableAmount,
            'tax_amount' => (string) $this->taxAmount,
            'exemption_reason_code' => $this->exemptionReasonCode,
            'exemption_reason_text' => $this->exemptionReasonText,
        ];
    }

    /** @param  array<string, string|null>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            category: (string) $data['category'],
            rate: BigDecimal::of((string) $data['rate']),
            taxableAmount: BigDecimal::of((string) $data['taxable_amount']),
            taxAmount: BigDecimal::of((string) $data['tax_amount']),
            exemptionReasonCode: $data['exemption_reason_code'] ?? null,
            exemptionReasonText: $data['exemption_reason_text'] ?? null,
        );
    }
}
