<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

/**
 * Validation layers in execution order (docs/architecture/02-module-architecture.md §5).
 * Application-level input validation happens in form requests before a document exists.
 */
enum ValidationLayer: string
{
    case Application = 'application';
    case Business = 'business';
    case Schema = 'schema';
    case ZatcaSdk = 'zatca_sdk';
    case Security = 'security';
    case Qr = 'qr';
    case Submission = 'submission';
}
