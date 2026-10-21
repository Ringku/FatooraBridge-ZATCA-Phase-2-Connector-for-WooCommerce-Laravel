<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks privileged roles (config access.mfa_required_roles) in the current organization
 * until the user has enabled MFA. Must run after the tenant is resolved.
 */
class RequireMfaForPrivilegedRoles
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user->mfa_enabled && $user->hasAnyRole(config('access.mfa_required_roles'))) {
            throw new ApiException('MFA_REQUIRED', 'Your role requires two-factor authentication. Enable it in your security settings.', 403);
        }

        return $next($request);
    }
}
