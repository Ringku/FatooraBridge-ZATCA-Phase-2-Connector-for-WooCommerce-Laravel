<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;

/**
 * Dashboard: stored validation results of every document type.
 */
class DashboardValidationController extends ValidationController
{
    protected ?DocumentType $documentType = null;
}
