<?php

use App\Modules\Integrations\Http\Controllers\ApiKeyController;
use App\Modules\Integrations\Http\Controllers\PingController;
use Illuminate\Support\Facades\Route;

// Dashboard
Route::prefix('app')->middleware(['api', 'auth:sanctum', 'tenant.session', 'mfa.privileged'])->group(function () {
    Route::get('api-keys', [ApiKeyController::class, 'index']);
    Route::post('api-keys', [ApiKeyController::class, 'store']);
    Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy']);
});

// Public API v1
Route::prefix('api/v1')->middleware(['api', 'api.key', 'throttle:public-api'])->group(function () {
    Route::get('ping', PingController::class);
});
