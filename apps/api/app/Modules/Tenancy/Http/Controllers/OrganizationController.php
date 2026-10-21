<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrganizationController extends Controller
{
    /** Organizations the signed-in user can act for (sent back as X-Organization-Id). */
    public function index(Request $request): JsonResponse
    {
        return ApiResponse::ok((new UserResource($request->user()))->toArray($request)['organizations']);
    }
}
