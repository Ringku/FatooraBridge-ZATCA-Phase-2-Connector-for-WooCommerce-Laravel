<?php

namespace App\Modules\Platform\Contracts;

use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Modules\Platform\Domain\Enums\AuditResult;
use App\Modules\Tenancy\Contracts\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records critical actions in the append-only audit log (docs/architecture/07 §6).
 * Called from use-case actions so the business intent is captured, not just row changes.
 * Values under sensitive keys are redacted before anything is written.
 */
final class AuditLogger
{
    private const SENSITIVE_KEY = '/pass(word)?|secret|token|otp|private|key_hash|recovery|credential|authorization/i';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $action,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?array $before = null,
        ?array $after = null,
        AuditResult $result = AuditResult::Success,
        ?string $organizationId = null,
        ?string $actorUserId = null,
    ): void {
        [$actorType, $actorId] = $this->resolveActor($actorUserId);
        $organizationId ??= $this->tenant->id();

        $row = [
            'id' => (string) Str::uuid7(),
            'occurred_at' => now(),
            'organization_id' => $organizationId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'ip' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 500, ''),
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'before' => $before === null ? null : json_encode($this->redact($before)),
            'after' => $after === null ? null : json_encode($this->redact($after)),
            'result' => $result->value,
            'request_id' => Context::get('request_id'),
        ];

        $insert = fn () => DB::table('audit_logs')->insert($row);

        // Row-level security only accepts rows for the organization in the session context.
        $organizationId === null || $organizationId === $this->tenant->id()
            ? $insert()
            : $this->tenant->run($organizationId, $insert);
    }

    /** @return array{0: string, 1: ?string} */
    private function resolveActor(?string $actorUserId): array
    {
        $apiKey = $this->request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);
        if ($apiKey instanceof ApiKeyPrincipal) {
            return ['api_key', $apiKey->id];
        }

        $userId = $actorUserId ?? $this->request->user()?->getAuthIdentifier();

        return $userId === null ? ['system', null] : ['user', (string) $userId];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }
}
