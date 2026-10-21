<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Contracts\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts every request with no organization in the database session and resets it
 * afterwards, so a reused connection can never carry a previous tenant's context.
 */
class ApplyDatabaseSessionContext
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->clear();

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenant->clear();
    }
}
