<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

use Brick\Math\BigDecimal;

final readonly class DocumentTotals
{
    public function __construct(
        public BigDecimal $lineExtension,
        public BigDecimal $allowances,
        public BigDecimal $charges,
        public BigDecimal $taxExclusive,
        public BigDecimal $tax,
        public BigDecimal $taxInclusive,
        public BigDecimal $prepaid,
        public BigDecimal $payable,
    ) {}

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'line_extension' => (string) $this->lineExtension,
            'allowances' => (string) $this->allowances,
            'charges' => (string) $this->charges,
            'tax_exclusive' => (string) $this->taxExclusive,
            'tax' => (string) $this->tax,
            'tax_inclusive' => (string) $this->taxInclusive,
            'prepaid' => (string) $this->prepaid,
            'payable' => (string) $this->payable,
        ];
    }
}
