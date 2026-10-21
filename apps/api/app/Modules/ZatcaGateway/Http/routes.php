<?php

use App\Modules\ZatcaGateway\Http\Controllers\SubmissionController;
use Illuminate\Support\Facades\Route;

// Public API v1
Route::prefix('api/v1')->middleware(['api', 'api.key', 'throttle:public-api'])->group(function () {
    Route::get('invoices/{id}/submission', [SubmissionController::class, 'show'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::post('invoices/{id}/submit', [SubmissionController::class, 'submit'])->whereUuid('id')->middleware('api.scope:invoices:submit');
    Route::post('invoices/{id}/retry', [SubmissionController::class, 'retry'])->whereUuid('id')->middleware('api.scope:invoices:submit');
});

// Dashboard
Route::prefix('app')->middleware(['api', 'auth:sanctum', 'tenant.session', 'mfa.privileged'])->group(function () {
    Route::get('documents/{id}/submission', [SubmissionController::class, 'dashboardShow'])->whereUuid('id');
    Route::post('documents/{id}/submit', [SubmissionController::class, 'dashboardSubmit'])->whereUuid('id');
    Route::post('documents/{id}/retry', [SubmissionController::class, 'dashboardRetry'])->whereUuid('id');
});
