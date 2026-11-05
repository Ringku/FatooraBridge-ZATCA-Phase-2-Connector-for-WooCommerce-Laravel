<?php

namespace App\Modules\ZatcaGateway\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\ZatcaGateway\Application\Actions\RetrySubmission;
use App\Modules\ZatcaGateway\Application\Jobs\SubmitDocumentJob;
use App\Modules\ZatcaGateway\Contracts\ErrorCatalog;
use App\Support\Http\ApiException;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ZATCA submission of a document: status and attempts, manual submit and retry. ZATCA's own
 * codes and messages are returned verbatim; catalog explanations are added beside them.
 */
class SubmissionController extends Controller
{
    /** GET /api/v1/invoices/{id}/submission */
    public function show(string $id, ErrorCatalog $catalog): JsonResponse
    {
        return ApiResponse::ok($this->present($this->invoice($id), $catalog));
    }

    /** POST /api/v1/invoices/{id}/submit: for documents created with auto_submit=false. */
    public function submit(string $id): JsonResponse
    {
        return $this->queueSubmission($this->invoice($id));
    }

    /** POST /api/v1/invoices/{id}/retry */
    public function retry(string $id, RetrySubmission $retry, ErrorCatalog $catalog): JsonResponse
    {
        return ApiResponse::ok($this->present($retry->handle($this->invoice($id)), $catalog), 202);
    }

    /** GET /app/documents/{id}/submission */
    public function dashboardShow(string $id, ErrorCatalog $catalog): JsonResponse
    {
        Gate::authorize('documents.view');

        return ApiResponse::ok($this->present(Document::query()->findOrFail($id), $catalog));
    }

    /** POST /app/documents/{id}/submit */
    public function dashboardSubmit(string $id): JsonResponse
    {
        Gate::authorize('documents.submit');

        return $this->queueSubmission(Document::query()->findOrFail($id));
    }

    /** POST /app/documents/{id}/retry */
    public function dashboardRetry(string $id, RetrySubmission $retry, ErrorCatalog $catalog): JsonResponse
    {
        Gate::authorize('documents.submit');

        return ApiResponse::ok($this->present($retry->handle(Document::query()->findOrFail($id)), $catalog), 202);
    }

    private function queueSubmission(Document $document): JsonResponse
    {
        if ($document->status !== DocumentStatus::Signed) {
            throw new ApiException('DOCUMENT_NOT_SUBMITTABLE', "A document in status {$document->status->value} cannot be submitted; it must be SIGNED.", 409);
        }
        SubmitDocumentJob::dispatch($document->organization_id, $document->id);

        return ApiResponse::ok(['id' => $document->id, 'status' => $document->status->value, 'queued' => true], 202);
    }

    /** @return array<string, mixed> */
    private function present(Document $document, ErrorCatalog $catalog): array
    {
        $submission = DB::table('submissions')->where('document_id', $document->id)->first();
        $attempts = $submission === null ? collect() : DB::table('submission_attempts as a')
            ->leftJoin('zatca_responses as r', 'r.submission_attempt_id', '=', 'a.id')
            ->where('a.submission_id', $submission->id)
            ->orderBy('a.attempt_no')
            ->get(['a.attempt_no', 'a.endpoint', 'a.http_status', 'a.outcome', 'a.failure_class', 'a.duration_ms', 'a.error_message', 'a.started_at', 'a.finished_at', 'r.status_value', 'r.validation_results']);

        return [
            'document_id' => $document->id,
            'document_status' => $document->status->value,
            'zatca_status' => $document->zatca_status,
            'submission' => $submission === null ? null : [
                'channel' => $submission->channel,
                'status' => $submission->status,
                'attempts' => $submission->attempt_count,
                'last_outcome' => $submission->last_outcome,
                'last_failure_class' => $submission->last_failure_class,
                'next_attempt_at' => $submission->next_attempt_at,
                'submitted_at' => $submission->submitted_at,
                'finalized_at' => $submission->finalized_at,
            ],
            'attempts' => $attempts->map(fn (object $attempt) => [
                'attempt_no' => $attempt->attempt_no,
                'endpoint' => $attempt->endpoint,
                'http_status' => $attempt->http_status,
                'outcome' => $attempt->outcome,
                'failure_class' => $attempt->failure_class,
                'zatca_status' => $attempt->status_value,
                'duration_ms' => $attempt->duration_ms,
                'error' => $attempt->error_message,
                'started_at' => $attempt->started_at,
                'finished_at' => $attempt->finished_at,
                'messages' => array_map(fn (array $message) => [
                    ...$message,
                    'explanation' => $catalog->explain('zatca_api', $message['code'] ?? null),
                ], json_decode((string) $attempt->validation_results, true) ?: []),
            ])->all(),
        ];
    }

    /** Public API: the document type of the route (/invoices, /credit-notes, /debit-notes). */
    private function invoice(string $id): Document
    {
        $type = request()->route()?->defaults['document_type'] ?? DocumentType::Invoice->value;

        return Document::query()->where('document_type', $type)->findOrFail($id);
    }
}
