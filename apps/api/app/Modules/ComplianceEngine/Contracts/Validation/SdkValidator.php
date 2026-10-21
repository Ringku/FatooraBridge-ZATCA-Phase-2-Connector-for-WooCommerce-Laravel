<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

/**
 * Adapter to the official ZATCA Compliance & Enablement Toolbox. Today it runs the Java CLI
 * locally; in production it will call the isolated sidecar (Decision D5) with the same
 * result contract. Passing it is a technical check, not ZATCA approval.
 */
interface SdkValidator
{
    public function validate(string $xml, bool $signed): LayerResult;

    /** The SDK's invoice hash for cross-checking our HashService; null when unavailable. */
    public function hash(string $xml): ?string;
}
