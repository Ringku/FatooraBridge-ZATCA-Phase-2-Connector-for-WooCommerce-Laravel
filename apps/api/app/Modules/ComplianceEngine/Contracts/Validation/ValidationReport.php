<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

/**
 * Results of all layers that ran. Local validation (business + schema) and the official
 * SDK are reported as separate statuses and never merged into a single verdict.
 */
final readonly class ValidationReport
{
    /** @param  list<LayerResult>  $layers */
    public function __construct(public array $layers) {}

    public function layer(ValidationLayer $layer): ?LayerResult
    {
        foreach ($this->layers as $result) {
            if ($result->layer === $layer) {
                return $result;
            }
        }

        return null;
    }

    /** passed | failed: our own checks (business rules and XSD). */
    public function localStatus(): LayerStatus
    {
        foreach ([ValidationLayer::Application, ValidationLayer::Business, ValidationLayer::Schema] as $layer) {
            if ($this->layer($layer)?->status === LayerStatus::Failed) {
                return LayerStatus::Failed;
            }
        }

        return LayerStatus::Passed;
    }

    /** Status of the official ZATCA SDK layer; unavailable when it did not run. */
    public function sdkStatus(): LayerStatus
    {
        return $this->layer(ValidationLayer::ZatcaSdk)?->status ?? LayerStatus::Unavailable;
    }

    public function isValid(): bool
    {
        return $this->localStatus() === LayerStatus::Passed;
    }

    /** @return list<ValidationIssue> */
    public function issues(?string $severity = null): array
    {
        $issues = array_merge([], ...array_map(fn (LayerResult $result) => $result->issues, $this->layers));

        return array_values($severity === null ? $issues : array_filter($issues, fn (ValidationIssue $issue) => $issue->severity === $severity));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'valid' => $this->isValid(),
            'statuses' => [
                'local_validation' => $this->localStatus()->value,
                'sdk_validation' => $this->sdkStatus()->value,
            ],
            'errors' => array_map(fn (ValidationIssue $issue) => $issue->toArray(), $this->issues(ValidationIssue::ERROR)),
            'warnings' => array_map(fn (ValidationIssue $issue) => $issue->toArray(), $this->issues(ValidationIssue::WARNING)),
            'layers' => array_map(fn (LayerResult $result) => $result->toArray(), $this->layers),
        ];
    }
}
