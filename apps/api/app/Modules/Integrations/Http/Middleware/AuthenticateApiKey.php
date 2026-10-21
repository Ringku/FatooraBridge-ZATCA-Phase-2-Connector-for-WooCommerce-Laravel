<?php

namespace App\Modules\Integrations\Http\Middleware;

use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Modules\Integrations\Domain\Services\ApiKeyIssuer;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates public-API requests by `Authorization: Bearer fb_{test|live}_…` and sets
 * the tenant context to the key's organization. The lookup goes through the
 * fb_resolve_api_key() definer function because RLS hides api_keys before a tenant is known.
 */
class AuthenticateApiKey
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        if (preg_match('/^fb_(test|live)_[A-Za-z0-9]{40}$/', $token) !== 1) {
            throw $this->unauthenticated();
        }

        $row = DB::selectOne('SELECT * FROM fb_resolve_api_key(?)', [ApiKeyIssuer::hash($token)]);
        if ($row === null) {
            throw $this->unauthenticated();
        }
        if ($row->revoked_at !== null || ($row->expires_at !== null && Carbon::parse($row->expires_at)->isPast())) {
            throw new ApiException('API_KEY_REVOKED', 'This API key has been revoked or has expired.', 401);
        }

        $allowlist = $row->ip_allowlist === null ? [] : json_decode($row->ip_allowlist, true);
        if ($allowlist !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowlist)) {
            throw new ApiException('IP_NOT_ALLOWED', 'Requests from this IP address are not allowed for this API key.', 403);
        }

        $this->tenant->set($row->organization_id);
        $request->attributes->set(ApiKeyPrincipal::REQUEST_ATTRIBUTE, new ApiKeyPrincipal(
            id: $row->id,
            organizationId: $row->organization_id,
            scopes: json_decode($row->scopes, true),
            environment: $row->environment,
            connectedStoreId: $row->connected_store_id,
        ));

        $this->touchLastUsed($row->id);

        return $next($request);
    }

    /** Records usage at most once per minute per key to avoid a write on every request. */
    private function touchLastUsed(string $apiKeyId): void
    {
        if (Cache::add("api_key_used:{$apiKeyId}", true, 60)) {
            DB::table('api_keys')->where('id', $apiKeyId)->update(['last_used_at' => now()]);
        }
    }

    private function unauthenticated(): ApiException
    {
        return new ApiException('UNAUTHENTICATED', 'A valid API key is required.', 401, headers: ['WWW-Authenticate' => 'Bearer']);
    }
}
