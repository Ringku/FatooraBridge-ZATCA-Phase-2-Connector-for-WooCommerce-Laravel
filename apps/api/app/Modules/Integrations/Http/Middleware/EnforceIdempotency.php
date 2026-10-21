<?php

namespace App\Modules\Integrations\Http\Middleware;

use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Support\Http\ApiException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key handling for create/submit endpoints (docs/architecture/04 §5).
 *
 * The unique (organization, endpoint, key) row is claimed before the handler runs, so two
 * concurrent requests cannot both execute. Server errors release the claim so the client
 * can retry; any other outcome is stored and replayed for the key's lifetime.
 */
class EnforceIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->headers->get(self::HEADER, '');
        if ($key === '') {
            throw new ApiException('IDEMPOTENCY_KEY_REQUIRED', 'Send an Idempotency-Key header with this request.', 400);
        }
        if (strlen($key) > 255 || preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            throw new ApiException('IDEMPOTENCY_KEY_INVALID', 'The Idempotency-Key must be 1-255 visible ASCII characters.', 400);
        }

        $organizationId = $this->tenant->require();
        $endpoint = $request->method().' '.$request->route()->uri();
        $requestHash = hash('sha256', $request->method()."\n".$request->path()."\n".$request->getContent());

        $existing = $this->claim($organizationId, $endpoint, $key, $requestHash, $request);
        if ($existing !== null) {
            return $this->replay($existing, $requestHash);
        }

        $response = $next($request);
        $this->complete($organizationId, $endpoint, $key, $response);

        return $response;
    }

    /** Returns the existing record, or null when this request now owns the key. */
    private function claim(string $organizationId, string $endpoint, string $key, string $requestHash, Request $request): ?object
    {
        $principal = $request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);
        $row = [
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'api_key_id' => $principal instanceof ApiKeyPrincipal ? $principal->id : null,
            'key' => $key,
            'endpoint' => $endpoint,
            'request_hash' => $requestHash,
            'state' => 'processing',
            'expires_at' => now()->addHours((int) config('fatoora.idempotency.ttl_hours')),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (DB::table('idempotency_keys')->insertOrIgnore($row) === 1) {
            return null;
        }

        $existing = $this->find($organizationId, $endpoint, $key);
        if ($existing !== null && Carbon::parse($existing->expires_at)->isPast()) {
            DB::table('idempotency_keys')->where('id', $existing->id)->delete();

            return DB::table('idempotency_keys')->insertOrIgnore([...$row, 'id' => (string) Str::uuid7()]) === 1
                ? null
                : $this->find($organizationId, $endpoint, $key);
        }

        return $existing;
    }

    private function replay(object $existing, string $requestHash): Response
    {
        if (! hash_equals($existing->request_hash, $requestHash)) {
            throw new ApiException('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with a different request.', 409);
        }
        if ($existing->state !== 'completed') {
            throw new ApiException('IDEMPOTENCY_IN_PROGRESS', 'A request with this Idempotency-Key is still being processed.', 409, headers: ['Retry-After' => '1']);
        }

        return new JsonResponse(
            json_decode((string) $existing->response_body, true),
            (int) $existing->response_status,
            ['Idempotent-Replayed' => 'true'],
        );
    }

    private function complete(string $organizationId, string $endpoint, string $key, Response $response): void
    {
        $query = DB::table('idempotency_keys')
            ->where('organization_id', $organizationId)
            ->where('endpoint', $endpoint)
            ->where('key', $key);

        if ($response->getStatusCode() >= 500) {
            $query->delete();

            return;
        }

        $query->update([
            'state' => 'completed',
            'response_status' => $response->getStatusCode(),
            'response_body' => $response->getContent() === '' ? null : $response->getContent(),
            'updated_at' => now(),
        ]);
    }

    private function find(string $organizationId, string $endpoint, string $key): ?object
    {
        return DB::table('idempotency_keys')
            ->where('organization_id', $organizationId)
            ->where('endpoint', $endpoint)
            ->where('key', $key)
            ->first();
    }
}
