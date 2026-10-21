<?php

namespace App\Modules\Integrations\Http\Middleware;

use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('api.scope:invoices:write')
 */
class RequireApiScope
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $principal = $request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);

        foreach ($scopes as $scope) {
            if (! $principal instanceof ApiKeyPrincipal || ! $principal->hasScope($scope)) {
                throw new ApiException('INSUFFICIENT_SCOPE', "This API key lacks the '{$scope}' scope.", 403);
            }
        }

        return $next($request);
    }
}
