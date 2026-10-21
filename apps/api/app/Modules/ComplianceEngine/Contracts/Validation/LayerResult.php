<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

final readonly class LayerResult
{
    /** @param  list<ValidationIssue>  $issues */
    public function __construct(
        public ValidationLayer $layer,
        public LayerStatus $status,
        public array $issues = [],
        public ?string $validatorVersion = null,
        public ?int $durationMs = null,
        /** Why a layer was skipped or unavailable. */
        public ?string $note = null,
    ) {}

    /** @param  list<ValidationIssue>  $issues */
    public static function fromIssues(ValidationLayer $layer, array $issues, ?string $validatorVersion = null, ?int $durationMs = null): self
    {
        $failed = array_filter($issues, fn (ValidationIssue $issue) => $issue->isError()) !== [];

        return new self($layer, $failed ? LayerStatus::Failed : LayerStatus::Passed, $issues, $validatorVersion, $durationMs);
    }

    public static function skipped(ValidationLayer $layer, string $note): self
    {
        return new self($layer, LayerStatus::Skipped, note: $note);
    }

    public static function unavailable(ValidationLayer $layer, string $note): self
    {
        return new self($layer, LayerStatus::Unavailable, note: $note);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'layer' => $this->layer->value,
            'status' => $this->status->value,
            'validator_version' => $this->validatorVersion,
            'duration_ms' => $this->durationMs,
            'note' => $this->note,
            'issues' => array_map(fn (ValidationIssue $issue) => $issue->toArray(), $this->issues),
        ];
    }
}
