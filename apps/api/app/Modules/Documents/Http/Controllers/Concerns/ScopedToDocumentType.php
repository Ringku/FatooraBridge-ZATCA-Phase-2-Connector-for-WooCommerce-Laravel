<?php

namespace App\Modules\Documents\Http\Controllers\Concerns;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;

/**
 * The public API serves each document type under its own path (/invoices, /credit-notes,
 * /debit-notes) through the same controllers; the route default `document_type` picks the type.
 * Without it the controller's own $documentType applies (null on dashboard routes: every type).
 */
trait ScopedToDocumentType
{
    protected function scopedType(): ?DocumentType
    {
        $type = request()->route()?->defaults['document_type'] ?? null;

        return is_string($type) ? DocumentType::from($type) : $this->documentType;
    }
}
