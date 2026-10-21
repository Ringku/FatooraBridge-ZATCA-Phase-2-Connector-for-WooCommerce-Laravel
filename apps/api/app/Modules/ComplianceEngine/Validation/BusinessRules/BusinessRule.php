<?php

namespace App\Modules\ComplianceEngine\Validation\BusinessRules;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;

/**
 * A group of related checks on the canonical document, run before any XML is produced so
 * problems are reported against API fields with a concrete fix. The official ZATCA rules
 * still run later in the SDK layer; these give earlier, clearer feedback.
 */
interface BusinessRule
{
    /** @return list<ValidationIssue> */
    public function check(CanonicalDocument $document): array;
}
