<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\Documents\Application\Actions\CreateDocument;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Models\DocumentEvent;
use App\Modules\Documents\Http\Queries\DocumentListQuery;
use App\Modules\Documents\Http\Requests\CreateInvoiceRequest;
use App\Modules\Documents\Http\Resources\DocumentResource;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public API: /api/v1/invoices
 */
class InvoiceController extends Controller
{
    /** Accepted for asynchronous processing; poll GET or subscribe to webhooks for the outcome. */
    public function store(CreateInvoiceRequest $request, CreateDocument $create): JsonResponse
    {
        $document = $create->handle($request->toData());

        return ApiResponse::ok(new DocumentResource($document->load(['lines', 'allowanceCharges'])), 202);
    }

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::paginated(
            DocumentListQuery::paginate($request, DocumentType::Invoice),
            fn (Document $document) => new DocumentResource($document),
        );
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::ok(new DocumentResource($this->find($id)->load(['lines', 'allowanceCharges'])));
    }

    public function timeline(string $id): JsonResponse
    {
        return ApiResponse::ok($this->find($id)->events->map(fn (DocumentEvent $event) => [
            'type' => $event->type,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'data' => $event->data,
            'actor_type' => $event->actor_type,
            'request_id' => $event->request_id,
            'occurred_at' => $event->occurred_at->toIso8601String(),
        ])->all());
    }

    private function find(string $id): Document
    {
        return Document::query()->where('document_type', DocumentType::Invoice)->findOrFail($id);
    }
}
