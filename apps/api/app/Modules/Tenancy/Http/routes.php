<?php

use App\Modules\Tenancy\Http\Controllers\OrganizationController;
use App\Modules\Tenancy\Http\Controllers\OrganizationProfileController;
use Illuminate\Support\Facades\Route;

Route::prefix('app')->middleware(['api', 'auth:sanctum'])->group(function () {
    Route::get('organizations', [OrganizationController::class, 'index']);
});

Route::prefix('app')->middleware(['api', 'auth:sanctum', 'tenant.session', 'mfa.privileged'])->group(function () {
    Route::get('organization', [OrganizationProfileController::class, 'show']);
    Route::put('organization', [OrganizationProfileController::class, 'update']);
});
