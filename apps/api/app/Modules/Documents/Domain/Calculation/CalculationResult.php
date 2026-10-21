<?php

namespace App\Modules\Documents\Domain\Calculation;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalAllowanceCharge;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalLine;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentTotals;
use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;

final readonly class CalculationResult
{
    /**
     * @param  list<CanonicalLine>  $lines
     * @param  list<CanonicalAllowanceCharge>  $allowanceCharges
     * @param  list<TaxSubtotal>  $taxSubtotals
     */
    public function __construct(
        public array $lines,
        public array $allowanceCharges,
        public array $taxSubtotals,
        public DocumentTotals $totals,
        public CalculationPolicy $policy,
    ) {}
}
