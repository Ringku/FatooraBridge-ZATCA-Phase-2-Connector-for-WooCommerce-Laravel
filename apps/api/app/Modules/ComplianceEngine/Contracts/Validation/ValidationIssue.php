<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

/**
 * One validation finding, in the error shape of docs/architecture/02 §5.
 * `source` says who produced it, so internal interpretation is never shown as ZATCA's verdict.
 */
final readonly class ValidationIssue
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public function __construct(
        public string $code,
        public string $message,
        public ValidationLayer $layer,
        public string $severity = self::ERROR,
        public ?string $field = null,
        public ?string $solution = null,
        /** internal | zatca_sdk | zatca_api */
        public string $source = 'internal',
        /** Where the rule comes from, e.g. "XML Std v1.2 BR-KSA-40". */
        public ?string $reference = null,
    ) {}

    public function isError(): bool
    {
        return $this->severity === self::ERROR;
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'field' => $this->field,
            'message' => $this->message,
            'severity' => $this->severity,
            'solution' => $this->solution,
            'layer' => $this->layer->value,
            'source' => $this->source,
            'reference' => $this->reference,
        ];
    }
}
