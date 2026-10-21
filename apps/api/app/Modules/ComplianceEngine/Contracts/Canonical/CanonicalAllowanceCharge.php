<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

use Brick\Math\BigDecimal;

/**
 * Document-level allowance (discount) or charge.
 */
final readonly class CanonicalAllowanceCharge
{
    public function __construct(
        public bool $isCharge,
        public BigDecimal $amount,
        public string $vatCategory,
        public BigDecimal $vatRate,
        public BigDecimal $vatAmount,
        public ?string $reason = null,
        public ?string $reasonCode = null,
    ) {}
}
