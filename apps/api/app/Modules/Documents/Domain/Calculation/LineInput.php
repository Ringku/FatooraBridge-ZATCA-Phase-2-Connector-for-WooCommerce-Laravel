<?php

namespace App\Modules\Documents\Domain\Calculation;

use Brick\Math\BigDecimal;

final readonly class LineInput
{
    public function __construct(
        public string $name,
        public BigDecimal $quantity,
        public BigDecimal $unitPrice,
        public string $vatCategory,
        public BigDecimal $vatRate,
        public ?BigDecimal $discount = null,
        public ?string $nameAr = null,
        public ?string $unitCode = null,
        public ?string $exemptionReasonCode = null,
        public ?string $exemptionReasonText = null,
        public ?string $productId = null,
    ) {}
}
