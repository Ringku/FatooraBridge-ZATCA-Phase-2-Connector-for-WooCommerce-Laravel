<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;

/**
 * Dashboard: QR and XML of every document type (invoices, credit and debit notes).
 */
class DashboardDocumentFileController extends DocumentFileController
{
    protected ?DocumentType $documentType = null;
}
