<?php

use App\Modules\Documents\Http\Controllers\DashboardDocumentController;
use App\Modules\Documents\Http\Controllers\DashboardDocumentFileController;
use App\Modules\Documents\Http\Controllers\DashboardSummaryController;
use App\Modules\Documents\Http\Controllers\DashboardValidationController;
use App\Modules\Documents\Http\Controllers\DocumentFileController;
use App\Modules\Documents\Http\Controllers\InvoiceController;
use App\Modules\Documents\Http\Controllers\ValidationController;
use Illuminate\Support\Facades\Route;

// Public API v1
Route::prefix('api/v1')->middleware(['api', 'api.key', 'throttle:public-api'])->group(function () {
    Route::post('invoices', [InvoiceController::class, 'store'])->middleware(['api.scope:invoices:write', 'idempotent']);
    Route::get('invoices', [InvoiceController::class, 'index'])->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}', [InvoiceController::class, 'show'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}/timeline', [InvoiceController::class, 'timeline'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}/validation', [ValidationController::class, 'show'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}/qr', [DocumentFileController::class, 'qr'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}/qr.svg', [DocumentFileController::class, 'qrSvg'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}/xml', [DocumentFileController::class, 'xml'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::get('invoices/{id}/pdf', [DocumentFileController::class, 'pdf'])->whereUuid('id')->middleware('api.scope:invoices:read');

    // Credit and debit notes: same endpoints as invoices under their own path and scopes.
    foreach (['credit-notes' => ['credit_note', 'credit_notes'], 'debit-notes' => ['debit_note', 'debit_notes']] as $path => [$type, $scope]) {
        Route::prefix($path)->group(function () use ($type, $scope) {
            Route::post('/', [InvoiceController::class, 'storeNote'])->defaults('document_type', $type)->middleware(["api.scope:{$scope}:write", 'idempotent']);
            Route::get('/', [InvoiceController::class, 'index'])->defaults('document_type', $type)->middleware("api.scope:{$scope}:read");
            Route::get('{id}', [InvoiceController::class, 'show'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
            Route::get('{id}/timeline', [InvoiceController::class, 'timeline'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
            Route::get('{id}/validation', [ValidationController::class, 'show'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
            Route::get('{id}/qr', [DocumentFileController::class, 'qr'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
            Route::get('{id}/qr.svg', [DocumentFileController::class, 'qrSvg'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
            Route::get('{id}/xml', [DocumentFileController::class, 'xml'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
            Route::get('{id}/pdf', [DocumentFileController::class, 'pdf'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
        });
    }

    // Dry run: nothing is stored or sent. Stricter limit because the SDK run is expensive.
    Route::post('validate', [ValidationController::class, 'validateDraft'])->middleware(['api.scope:validate', 'throttle:validate']);
});

// Dashboard
Route::prefix('app')->middleware(['api', 'auth:sanctum', 'tenant.session', 'mfa.privileged'])->group(function () {
    Route::get('dashboard/summary', DashboardSummaryController::class);
    Route::get('documents', [DashboardDocumentController::class, 'index']);
    Route::get('documents/{id}', [DashboardDocumentController::class, 'show'])->whereUuid('id');
    Route::get('documents/{id}/timeline', [DashboardDocumentController::class, 'timeline'])->whereUuid('id');

    Route::middleware('can:documents.view')->group(function () {
        Route::get('documents/{id}/validation', [DashboardValidationController::class, 'show'])->whereUuid('id');
        Route::get('documents/{id}/qr.svg', [DashboardDocumentFileController::class, 'qrSvg'])->whereUuid('id');
        Route::get('documents/{id}/xml', [DashboardDocumentFileController::class, 'xml'])->whereUuid('id');
        Route::get('documents/{id}/pdf', [DashboardDocumentFileController::class, 'pdf'])->whereUuid('id');
    });
});
