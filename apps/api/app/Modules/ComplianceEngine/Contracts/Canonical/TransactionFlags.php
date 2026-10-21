<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

/**
 * Invoice transaction flags carried in positions 3-7 of the KSA-2 transaction code
 * (XML Implementation Standard v1.2, BR-KSA-06: NNPNESB).
 */
final readonly class TransactionFlags
{
    public function __construct(
        public bool $thirdParty = false,
        public bool $nominal = false,
        public bool $export = false,
        public bool $summary = false,
        public bool $selfBilled = false,
    ) {}
}
