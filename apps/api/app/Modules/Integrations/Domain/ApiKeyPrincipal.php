<?php

namespace App\Modules\Integrations\Domain;

/**
 * The authenticated API key for the current public-API request.
 */
final readonly class ApiKeyPrincipal
{
    public const REQUEST_ATTRIBUTE = 'api_key';

    /** @param  list<string>  $scopes */
    public function __construct(
        public string $id,
        public string $organizationId,
        public array $scopes,
        public string $environment,
        public ?string $connectedStoreId,
    ) {}

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
