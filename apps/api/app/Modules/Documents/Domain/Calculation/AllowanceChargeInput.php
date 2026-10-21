<?php

namespace App\Modules\Documents\Domain\Calculation;

use Brick\Math\BigDecimal;

final readonly class AllowanceChargeInput
{
    public function __construct(
        public bool $isCharge,
        public BigDecimal $amount,
        public string $vatCategory,
        public BigDecimal $vatRate,
        public ?string $reason = null,
        public ?string $reasonCode = null,
    ) {}
}
