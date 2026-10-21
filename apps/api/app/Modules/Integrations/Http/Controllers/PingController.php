<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Connection test for integrations: confirms the key works and what it can do.
 */
class PingController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var ApiKeyPrincipal $principal */
        $principal = $request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);

        return ApiResponse::ok([
            'organization_id' => $principal->organizationId,
            'api_key_id' => $principal->id,
            'environment' => $principal->environment,
            'scopes' => $principal->scopes,
        ]);
    }
}
