<?php

namespace App\Modules\ComplianceEngine\Contracts\Xml;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Xml\UblNode;

/**
 * Maps a canonical document to a UBL element tree for one version of the ZATCA XML
 * Implementation Standard. Versions live side by side and are never edited once used,
 * so historical documents can always be regenerated with the mapper that produced them.
 */
interface UblMapper
{
    /** Registry key recorded on the documents it produces, e.g. "zatca-ubl-1.2". */
    public function key(): string;

    /** Unsigned document: no UBL extensions, cryptographic stamp or QR code yet. */
    public function map(CanonicalDocument $document, ChainContext $chain): UblNode;
}
