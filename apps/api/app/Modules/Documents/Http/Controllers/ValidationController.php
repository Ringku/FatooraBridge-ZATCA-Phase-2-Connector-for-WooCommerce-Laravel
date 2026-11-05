<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationPipeline;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationReport;
use App\Modules\ComplianceEngine\Validation\IssueLocalizer;
use App\Modules\Documents\Application\Actions\CreateDocument;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Http\Controllers\Concerns\ScopedToDocumentType;
use App\Modules\Documents\Http\Requests\CreateInvoiceRequest;
use App\Support\Http\ApiException;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Dry-run validation (nothing is stored, nothing is sent to ZATCA) and stored results.
 */
class ValidationController extends Controller
{
    use ScopedToDocumentType;

    /** The public API serves invoices here; the dashboard subclass serves every document type. */
    protected ?DocumentType $documentType = DocumentType::Invoice;

    /** POST /api/v1/validate: same body as POST /api/v1/invoices; ?sdk=1 adds the official SDK. */
    public function validateDraft(CreateInvoiceRequest $request, CreateDocument $create, ValidationPipeline $pipeline, IssueLocalizer $localizer): JsonResponse
    {
        try {
            $report = $pipeline->validate($create->draft($request->toData()), $request->boolean('sdk'));
        } catch (ApiException $e) {
            if ($e->errorCode !== 'INVALID_INVOICE') {
                throw $e;
            }
            $report = new ValidationReport([LayerResult::fromIssues(ValidationLayer::Application, array_map(
                fn (array $detail) => new ValidationIssue(
                    code: $detail['code'],
                    message: $detail['message'],
                    layer: ValidationLayer::Application,
                    field: $detail['field'] ?? null,
                    solution: $detail['solution'] ?? null,
                ),
                $e->details,
            ))]);
        }

        return ApiResponse::ok($localizer->localizeReport($report->toArray()));
    }

    /** GET /api/v1/invoices/{id}/validation: the latest stored result of each layer. */
    public function show(string $id, IssueLocalizer $localizer): JsonResponse
    {
        $document = Document::query()
            ->when($this->scopedType(), fn ($q, DocumentType $type) => $q->where('document_type', $type))
            ->findOrFail($id);

        $results = DB::table('validation_results')
            ->where('document_id', $document->id)
            ->orderByDesc('created_at')
            ->get()
            ->unique('layer');

        $errors = DB::table('validation_errors')
            ->whereIn('validation_result_id', $results->pluck('id'))
            ->get()
            ->groupBy('validation_result_id');

        return ApiResponse::ok([
            'statuses' => [
                'local_validation' => $document->local_validation_status,
                'sdk_validation' => $document->sdk_validation_status,
            ],
            'layers' => $results->values()->map(fn (object $result) => [
                'layer' => $result->layer,
                'status' => LayerStatus::from($result->status)->value,
                'validator_version' => $result->validator_version,
                'note' => $result->note,
                'validated_at' => $result->created_at,
                'issues' => $localizer->localizeAll($errors->get($result->id, collect())->map(fn (object $issue) => [
                    'code' => $issue->code,
                    'field' => $issue->field,
                    'message' => $issue->message,
                    'severity' => $issue->severity,
                    'solution' => $issue->solution,
                    'source' => $issue->source,
                    'reference' => $issue->reference,
                ])->values()->all()),
            ])->all(),
        ]);
    }
}
