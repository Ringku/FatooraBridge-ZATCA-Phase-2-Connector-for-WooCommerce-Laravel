<?php

namespace App\Modules\Platform\Contracts;

use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use Illuminate\Http\Request;

/**
 * Who is acting in the current request: an API key, a signed-in user, or the system.
 */
final class CurrentActor
{
    public function __construct(private readonly Request $request) {}

    /** @return array{0: string, 1: ?string} [actor_type, actor_id] */
    public function resolve(?string $fallbackUserId = null): array
    {
        $apiKey = $this->request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);
        if ($apiKey instanceof ApiKeyPrincipal) {
            return ['api_key', $apiKey->id];
        }

        $userId = $fallbackUserId ?? $this->request->user()?->getAuthIdentifier();

        return $userId === null ? ['system', null] : ['user', (string) $userId];
    }
}
