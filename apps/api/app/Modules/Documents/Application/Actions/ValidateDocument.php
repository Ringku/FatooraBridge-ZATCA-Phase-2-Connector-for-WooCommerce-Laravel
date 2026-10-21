<?php

namespace App\Modules\Documents\Application\Actions;

use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationPipeline;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationReport;
use App\Modules\Documents\Application\Jobs\SignDocumentJob;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\CanonicalDocumentFactory;
use App\Modules\Documents\Domain\Services\DocumentStateMachine;
use App\Modules\Documents\Domain\Services\DocumentTimeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Runs the pre-signing validation layers for a stored document, stores every layer's result,
 * updates the document's local and SDK statuses, and moves a failing QUEUED document to
 * VALIDATION_FAILED. Documents already in the signing chain are never re-validated here.
 */
final class ValidateDocument
{
    public function __construct(
        private readonly ValidationPipeline $pipeline,
        private readonly CanonicalDocumentFactory $canonical,
        private readonly DocumentStateMachine $stateMachine,
        private readonly DocumentTimeline $timeline,
    ) {}

    public function handle(Document $document, bool $withSdk): ?ValidationReport
    {
        if (! $document->status->isEditable()) {
            return null;
        }

        $report = $this->pipeline->validate($this->canonical->fromModel($document), $withSdk);

        DB::transaction(function () use ($document, $report, $withSdk) {
            foreach ($report->layers as $layer) {
                $this->store($document, $layer);
            }

            $updates = ['local_validation_status' => $report->localStatus()->value];
            if ($withSdk) {
                $updates['sdk_validation_status'] = $report->sdkStatus()->value;
            }
            $document->forceFill($updates)->save();

            $this->timeline->record($document, 'validated', data: [
                'local_validation' => $report->localStatus()->value,
                'sdk_validation' => $report->sdkStatus()->value,
                'errors' => count($report->issues(ValidationIssue::ERROR)),
                'warnings' => count($report->issues(ValidationIssue::WARNING)),
            ]);

            if ($report->localStatus() === LayerStatus::Failed && $document->status === DocumentStatus::Queued) {
                $this->stateMachine->transition($document, DocumentStatus::ValidationFailed, [
                    'codes' => array_values(array_unique(array_map(fn (ValidationIssue $issue) => $issue->code, $report->issues(ValidationIssue::ERROR)))),
                ]);
            }
        });

        if ($report->isValid() && $document->status === DocumentStatus::Queued && config('fatoora.signing.auto')) {
            SignDocumentJob::dispatch($document->organization_id, $document->id)->afterCommit();
        }

        return $report;
    }

    private function store(Document $document, LayerResult $layer): void
    {
        $resultId = (string) Str::uuid7();
        DB::table('validation_results')->insert([
            'id' => $resultId,
            'organization_id' => $document->organization_id,
            'document_id' => $document->id,
            'layer' => $layer->layer->value,
            'status' => $layer->status->value,
            'validator_version' => $layer->validatorVersion,
            'compliance_version_id' => $document->compliance_version_id,
            'duration_ms' => $layer->durationMs,
            'note' => $layer->note,
            'created_at' => now(),
        ]);

        DB::table('validation_errors')->insert(array_map(fn (ValidationIssue $issue) => [
            'id' => (string) Str::uuid7(),
            'organization_id' => $document->organization_id,
            'validation_result_id' => $resultId,
            'code' => $issue->code,
            'field' => $issue->field,
            'severity' => $issue->severity,
            'message' => $issue->message,
            'solution' => $issue->solution,
            'source' => $issue->source,
            'reference' => $issue->reference,
        ], $layer->issues));
    }
}
