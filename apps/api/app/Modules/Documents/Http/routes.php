<?php

use App\Modules\Documents\Http\Controllers\DashboardDocumentController;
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

    // Dry run: nothing is stored or sent. Stricter limit because the SDK run is expensive.
    Route::post('validate', [ValidationController::class, 'validateDraft'])->middleware(['api.scope:validate', 'throttle:validate']);
});

// Dashboard
Route::prefix('app')->middleware(['api', 'auth:sanctum', 'tenant.session', 'mfa.privileged'])->group(function () {
    Route::get('documents', [DashboardDocumentController::class, 'index']);
    Route::get('documents/{id}', [DashboardDocumentController::class, 'show'])->whereUuid('id');
});
