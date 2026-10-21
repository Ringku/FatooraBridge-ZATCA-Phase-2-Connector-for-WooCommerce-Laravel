<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Http\Queries\DocumentListQuery;
use App\Modules\Documents\Http\Resources\DocumentResource;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Dashboard: all document types of the current organization.
 */
class DashboardDocumentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('documents.view');

        return ApiResponse::paginated(
            DocumentListQuery::paginate($request),
            fn (Document $document) => new DocumentResource($document),
        );
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('documents.view');

        return ApiResponse::ok(new DocumentResource(
            Document::query()->with(['lines', 'allowanceCharges'])->findOrFail($id)
        ));
    }
}
