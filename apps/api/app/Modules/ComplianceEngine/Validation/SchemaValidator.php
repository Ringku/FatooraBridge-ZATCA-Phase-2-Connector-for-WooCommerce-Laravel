<?php

namespace App\Modules\ComplianceEngine\Validation;

use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use DOMDocument;

/**
 * UBL 2.1 Invoice XSD validation (validation layer 3). The schema files are configured,
 * not bundled; without them the layer reports "unavailable", never "passed".
 */
final class SchemaValidator
{
    public function __construct(private readonly ?string $xsdPath) {}

    public function validate(string $xml): LayerResult
    {
        if ($this->xsdPath === null || ! is_file($this->xsdPath)) {
            return LayerResult::unavailable(ValidationLayer::Schema, 'UBL 2.1 XSD not configured (FATOORA_UBL_XSD).');
        }

        $started = hrtime(true);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument;
            $loaded = $dom->loadXML($xml, LIBXML_NONET);
            $valid = $loaded && $dom->schemaValidate($this->xsdPath, LIBXML_NONET);

            $issues = $valid ? [] : array_map(fn (\LibXMLError $error) => new ValidationIssue(
                code: 'XSD_INVALID',
                message: trim($error->message),
                layer: ValidationLayer::Schema,
                field: "line {$error->line}",
                solution: 'The generated XML does not match the UBL 2.1 schema. This is a platform defect; contact support with the request id.',
                reference: 'UBL 2.1 Invoice XSD (XML Std v1.2 §12)',
            ), libxml_get_errors());

            return LayerResult::fromIssues(ValidationLayer::Schema, $issues, 'UBL-Invoice-2.1.xsd', intdiv(hrtime(true) - $started, 1_000_000));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
