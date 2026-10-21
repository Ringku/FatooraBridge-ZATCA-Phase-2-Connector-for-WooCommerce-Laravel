<?php

namespace App\Modules\Documents\Domain\Calculation;

enum VatStrategy: string
{
    /** VAT is rounded on every line and allowance/charge; category VAT is their sum. */
    case PerLine = 'per_line';

    /** VAT is computed once per (category, rate) from the summed taxable amount. */
    case PerCategory = 'per_category';
}
