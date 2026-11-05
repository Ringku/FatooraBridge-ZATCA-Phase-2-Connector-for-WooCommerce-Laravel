<?php

use App\Modules\ZatcaGateway\Http\Controllers\EgsOnboardingController;
use App\Modules\ZatcaGateway\Http\Controllers\SubmissionController;
use Illuminate\Support\Facades\Route;

// Public API v1
Route::prefix('api/v1')->middleware(['api', 'api.key', 'throttle:public-api'])->group(function () {
    Route::get('invoices/{id}/submission', [SubmissionController::class, 'show'])->whereUuid('id')->middleware('api.scope:invoices:read');
    Route::post('invoices/{id}/submit', [SubmissionController::class, 'submit'])->whereUuid('id')->middleware('api.scope:invoices:submit');
    Route::post('invoices/{id}/retry', [SubmissionController::class, 'retry'])->whereUuid('id')->middleware('api.scope:invoices:submit');

    // Notes are submitted with the same scope as invoices; reading follows the note's own scope.
    foreach (['credit-notes' => ['credit_note', 'credit_notes'], 'debit-notes' => ['debit_note', 'debit_notes']] as $path => [$type, $scope]) {
        Route::get("{$path}/{id}/submission", [SubmissionController::class, 'show'])->defaults('document_type', $type)->whereUuid('id')->middleware("api.scope:{$scope}:read");
        Route::post("{$path}/{id}/submit", [SubmissionController::class, 'submit'])->defaults('document_type', $type)->whereUuid('id')->middleware('api.scope:invoices:submit');
        Route::post("{$path}/{id}/retry", [SubmissionController::class, 'retry'])->defaults('document_type', $type)->whereUuid('id')->middleware('api.scope:invoices:submit');
    }
});

// Dashboard
Route::prefix('app')->middleware(['api', 'auth:sanctum', 'tenant.session', 'mfa.privileged'])->group(function () {
    Route::get('documents/{id}/submission', [SubmissionController::class, 'dashboardShow'])->whereUuid('id');
    Route::post('documents/{id}/submit', [SubmissionController::class, 'dashboardSubmit'])->whereUuid('id');
    Route::post('documents/{id}/retry', [SubmissionController::class, 'dashboardRetry'])->whereUuid('id');

    Route::get('egs-units', [EgsOnboardingController::class, 'index']);
    Route::post('egs-units', [EgsOnboardingController::class, 'store']);
    Route::post('egs-units/{id}/renew', [EgsOnboardingController::class, 'renew'])->whereUuid('id');
    Route::get('onboarding/{id}', [EgsOnboardingController::class, 'show'])->whereUuid('id');
    Route::post('onboarding/{id}/compliance-csid', [EgsOnboardingController::class, 'complianceCsid'])->whereUuid('id');
    Route::post('onboarding/{id}/compliance-checks', [EgsOnboardingController::class, 'complianceChecks'])->whereUuid('id');
    Route::post('onboarding/{id}/production-csid', [EgsOnboardingController::class, 'productionCsid'])->whereUuid('id');
});
