<?php

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MfaController;
use Illuminate\Support\Facades\Route;

Route::prefix('app/auth')->middleware('api')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('mfa/challenge', [AuthController::class, 'completeMfa']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);

        Route::post('mfa/totp', [MfaController::class, 'begin']);
        Route::post('mfa/totp/confirm', [MfaController::class, 'confirm']);
        Route::delete('mfa/totp', [MfaController::class, 'disable']);
    });
});
