<?php

namespace App\Modules\Integrations\Domain\Services;

use App\Modules\Integrations\Domain\Models\ApiKey;
use App\Modules\Platform\Contracts\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Issues and revokes API keys for the current organization. Only a SHA-256 hash is
 * stored; the plaintext key is returned once at creation and cannot be recovered.
 */
final class ApiKeyIssuer
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $ipAllowlist
     * @return array{api_key: ApiKey, plaintext: string}
     */
    public function issue(
        string $name,
        array $scopes,
        string $environment,
        ?string $createdBy,
        ?CarbonInterface $expiresAt = null,
        ?array $ipAllowlist = null,
        ?string $connectedStoreId = null,
    ): array {
        $prefix = "fb_{$environment}_";
        $plaintext = $prefix.Str::random(40);

        $apiKey = ApiKey::create([
            'name' => $name,
            'prefix' => $prefix,
            'key_hash' => self::hash($plaintext),
            'last_four' => substr($plaintext, -4),
            'scopes' => array_values(array_unique($scopes)),
            'environment' => $environment,
            'ip_allowlist' => $ipAllowlist,
            'connected_store_id' => $connectedStoreId,
            'created_by' => $createdBy,
            'expires_at' => $expiresAt,
        ]);

        $this->audit->record('api_key.issued', 'api_key', $apiKey->id, after: [
            'name' => $name, 'scopes' => $apiKey->scopes, 'environment' => $environment, 'last_four' => $apiKey->last_four,
        ]);

        return ['api_key' => $apiKey, 'plaintext' => $plaintext];
    }

    public function revoke(ApiKey $apiKey): void
    {
        if ($apiKey->revoked_at !== null) {
            return;
        }

        $apiKey->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('api_key.revoked', 'api_key', $apiKey->id, after: ['name' => $apiKey->name, 'last_four' => $apiKey->last_four]);
    }
}
