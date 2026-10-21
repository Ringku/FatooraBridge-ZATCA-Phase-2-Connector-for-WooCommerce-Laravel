<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

/**
 * Reference from a credit/debit note to the invoice it corrects.
 */
final readonly class BillingReference
{
    public function __construct(
        public string $number,
        public ?string $issueDate = null,
        public ?string $reason = null,
        public ?string $reasonCode = null,
    ) {}
}
