<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Integrations\Domain\Enums\ApiScope;
use App\Modules\Integrations\Domain\Models\ApiKey;
use App\Modules\Integrations\Domain\Services\ApiKeyIssuer;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Dashboard management of the current organization's API keys.
 */
class ApiKeyController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('api_keys.view');

        return ApiResponse::ok(ApiKey::query()->latest()->get()->map($this->present(...))->all());
    }

    public function store(Request $request, ApiKeyIssuer $issuer): JsonResponse
    {
        Gate::authorize('api_keys.manage');
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'environment' => ['required', Rule::in(['test', 'live'])],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(ApiScope::values())],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'ip_allowlist' => ['nullable', 'array', 'max:20'],
            'ip_allowlist.*' => ['string', 'max:64', function (string $attribute, mixed $value, \Closure $fail) {
                $address = explode('/', (string) $value, 2)[0];
                if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                    $fail('Each entry must be an IP address or CIDR range.');
                }
            }],
        ]);

        $issued = $issuer->issue(
            name: $input['name'],
            scopes: $input['scopes'],
            environment: $input['environment'],
            createdBy: (string) $request->user()->getAuthIdentifier(),
            expiresAt: isset($input['expires_at']) ? Carbon::parse($input['expires_at']) : null,
            ipAllowlist: $input['ip_allowlist'] ?? null,
        );

        // The only time the plaintext key is ever returned.
        return ApiResponse::ok([...$this->present($issued['api_key']), 'key' => $issued['plaintext']], 201);
    }

    public function destroy(ApiKey $apiKey, ApiKeyIssuer $issuer): JsonResponse
    {
        Gate::authorize('api_keys.manage');
        $issuer->revoke($apiKey);

        return ApiResponse::ok($this->present($apiKey->refresh()));
    }

    /** @return array<string, mixed> */
    private function present(ApiKey $apiKey): array
    {
        return [
            'id' => $apiKey->id,
            'name' => $apiKey->name,
            'environment' => $apiKey->environment,
            'masked_key' => $apiKey->prefix.'…'.$apiKey->last_four,
            'scopes' => $apiKey->scopes,
            'ip_allowlist' => $apiKey->ip_allowlist,
            'active' => $apiKey->isActive(),
            'last_used_at' => $apiKey->last_used_at?->toIso8601String(),
            'expires_at' => $apiKey->expires_at?->toIso8601String(),
            'revoked_at' => $apiKey->revoked_at?->toIso8601String(),
            'created_at' => $apiKey->created_at?->toIso8601String(),
        ];
    }
}
