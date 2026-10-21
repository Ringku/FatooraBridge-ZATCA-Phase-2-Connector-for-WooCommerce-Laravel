<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Contracts\TenantContext;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard requests name their organization in X-Organization-Id. The user must be an
 * active member of an active organization; anything else is reported as not found so
 * other tenants' ids cannot be probed.
 *
 * Agency access to client organizations is added in Phase 14.
 */
class ResolveSessionTenant
{
    public const HEADER = 'X-Organization-Id';

    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organizationId = (string) $request->headers->get(self::HEADER, '');
        if (! Str::isUuid($organizationId)) {
            throw new ApiException('ORGANIZATION_REQUIRED', 'Send the organization id in the X-Organization-Id header.', 400);
        }

        $isMember = $request->user()
            ->organizations()
            ->whereKey($organizationId)
            ->where('organizations.status', 'active')
            ->wherePivot('status', 'active')
            ->exists();

        if (! $isMember) {
            throw ApiException::notFound();
        }

        $this->tenant->set($organizationId);
        $request->user()->unsetRelation('roles')->unsetRelation('permissions');

        return $next($request);
    }
}
