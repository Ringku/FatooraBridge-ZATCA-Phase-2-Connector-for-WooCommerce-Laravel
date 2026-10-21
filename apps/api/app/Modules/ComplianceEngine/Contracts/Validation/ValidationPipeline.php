<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Validation\BusinessRules\BusinessRule;
use App\Modules\ComplianceEngine\Validation\SchemaValidator;

/**
 * Runs the validation layers that apply before signing: business rules on the canonical
 * document, UBL XSD on the generated XML, and (optionally) the official ZATCA SDK.
 * Security, QR and submission layers are added by the signing and submission phases.
 */
final class ValidationPipeline
{
    /**
     * @param  list<BusinessRule>  $rules
     * @param  list<string>  $disabledRuleCodes  issue codes switched off by configuration
     */
    public function __construct(
        private readonly array $rules,
        private readonly array $disabledRuleCodes,
        private readonly XmlEngine $xml,
        private readonly SchemaValidator $schema,
        private readonly SdkValidator $sdk,
    ) {}

    public function validate(CanonicalDocument $document, bool $withSdk = false, ?string $mapperKey = null): ValidationReport
    {
        $started = hrtime(true);
        $issues = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->check($document) as $issue) {
                if (! in_array($issue->code, $this->disabledRuleCodes, true)) {
                    $issues[] = $issue;
                }
            }
        }
        $layers = [LayerResult::fromIssues(ValidationLayer::Business, $issues, 'fatoora-rules', intdiv(hrtime(true) - $started, 1_000_000))];

        // Unsigned structure check: the chain position is a placeholder until signing.
        $xml = $this->xml->generate($document, ChainContext::first(), $mapperKey)->xml;
        $schema = $this->schema->validate($xml);
        $layers[] = $schema;

        $layers[] = match (true) {
            ! $withSdk => LayerResult::skipped(ValidationLayer::ZatcaSdk, 'Not requested.'),
            $schema->status === LayerStatus::Failed => LayerResult::skipped(ValidationLayer::ZatcaSdk, 'XSD validation failed.'),
            default => $this->sdk->validate($xml, signed: false),
        };

        return new ValidationReport($layers);
    }
}
