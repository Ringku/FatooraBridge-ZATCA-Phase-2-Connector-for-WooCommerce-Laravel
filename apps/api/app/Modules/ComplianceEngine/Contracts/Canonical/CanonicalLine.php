<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

use Brick\Math\BigDecimal;

final readonly class CanonicalLine
{
    public function __construct(
        public int $lineNo,
        public string $name,
        public BigDecimal $quantity,
        public BigDecimal $unitPrice,
        public BigDecimal $discount,
        /** Quantity x unit price - discount, rounded to the document scale. */
        public BigDecimal $netAmount,
        public string $vatCategory,
        public BigDecimal $vatRate,
        public BigDecimal $vatAmount,
        public BigDecimal $totalInclVat,
        public ?string $nameAr = null,
        public ?string $unitCode = null,
        public ?string $exemptionReasonCode = null,
        public ?string $exemptionReasonText = null,
        public ?string $productId = null,
    ) {}
}
