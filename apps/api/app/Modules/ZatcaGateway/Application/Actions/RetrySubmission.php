<?php

namespace App\Modules\ZatcaGateway\Application\Actions;

use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\DocumentStateMachine;
use App\Modules\ZatcaGateway\Application\Jobs\SubmitDocumentJob;
use App\Modules\ZatcaGateway\Domain\SubmissionStatus;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Manual retry of a FAILED submission (docs/architecture/05 §4: FAILED -> RETRYING). Starts a
 * new retry round and resends the identical signed XML. Rejected documents cannot be retried:
 * they are corrected with a credit or debit note.
 */
final class RetrySubmission
{
    public function __construct(private readonly DocumentStateMachine $stateMachine) {}

    /** @throws ApiException SUBMISSION_NOT_RETRYABLE */
    public function handle(Document $document): Document
    {
        DB::transaction(function () use ($document) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->getKey());
            $submission = DB::table('submissions')->where('document_id', $locked->id)->lockForUpdate()->first();
            if ($locked->status !== DocumentStatus::Failed || $submission?->status !== SubmissionStatus::Failed->value) {
                throw new ApiException('SUBMISSION_NOT_RETRYABLE', 'Only documents whose submission failed can be retried.', 409);
            }

            DB::table('submissions')->where('id', $submission->id)->update([
                'status' => SubmissionStatus::RetryScheduled->value,
                'round_started_at_attempt' => $submission->attempt_count,
                'next_attempt_at' => now(),
                'finalized_at' => null,
                'updated_at' => now(),
            ]);
            $locked->forceFill(['zatca_status' => 'retrying'])->save();
            $this->stateMachine->transition($locked, DocumentStatus::Retrying, ['reason' => 'manual_retry']);
            $document->setRawAttributes($locked->getAttributes(), sync: true);

            SubmitDocumentJob::dispatch($locked->organization_id, $locked->id)->afterCommit();
        });

        return $document;
    }
}
