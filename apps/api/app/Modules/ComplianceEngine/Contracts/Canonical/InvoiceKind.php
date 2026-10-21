<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

/**
 * Standard (B2B) or simplified (B2C). Routing to clearance or reporting is decided by the
 * compliance profile, not by this enum (register items Z-API-06, Z-API-07).
 */
enum InvoiceKind: string
{
    case Standard = 'standard';
    case Simplified = 'simplified';
}
