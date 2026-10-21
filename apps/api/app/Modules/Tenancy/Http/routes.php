<?php

use App\Modules\Tenancy\Http\Controllers\OrganizationController;
use Illuminate\Support\Facades\Route;

Route::prefix('app')->middleware(['api', 'auth:sanctum'])->group(function () {
    Route::get('organizations', [OrganizationController::class, 'index']);
});
