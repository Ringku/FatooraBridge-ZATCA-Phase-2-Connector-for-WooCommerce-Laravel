<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Identity\Application\Actions\RegisterAccount;
use App\Modules\Integrations\Domain\Services\ApiKeyIssuer;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use App\Modules\Tenancy\Domain\Models\Organization;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Support\Str;

/**
 * Builds accounts through the real use cases so tests exercise the same paths as production.
 */
trait InteractsWithAccounts
{
    protected const PASSWORD = 'correct-horse-battery-staple';

    protected function seedAccessControl(): void
    {
        $this->seed(AccessControlSeeder::class);
    }

    /** @return array{user: User, organization: Organization} */
    protected function registerAccount(OrganizationType $type = OrganizationType::Merchant, ?string $role = null): array
    {
        $account = app(RegisterAccount::class)->handle(
            name: 'Test User',
            email: Str::lower(Str::random(10)).'@example.test',
            password: self::PASSWORD,
            organizationName: 'Org '.Str::random(6),
            type: $type,
            locale: 'en',
        );

        if ($role !== null) {
            app(TenantContext::class)->run($account['organization']->id, fn () => $account['user']->syncRoles([$role]));
        }

        $account['user']->unsetRelation('roles');

        return $account;
    }

    /** Adds an existing user to an organization with a role. */
    protected function addMember(Organization $organization, User $user, string $role): void
    {
        $organization->users()->attach($user->id, ['status' => 'active', 'joined_at' => now()]);
        app(TenantContext::class)->run($organization->id, fn () => $user->assignRole($role));
        $user->unsetRelation('roles');
    }

    /**
     * @param  list<string>  $scopes
     * @return string plaintext key
     */
    protected function issueApiKey(Organization $organization, array $scopes = ['invoices:read'], string $environment = 'test', ?array $ipAllowlist = null): string
    {
        return app(TenantContext::class)->run($organization->id, fn () => app(ApiKeyIssuer::class)->issue(
            name: 'Test key',
            scopes: $scopes,
            environment: $environment,
            createdBy: null,
            ipAllowlist: $ipAllowlist,
        )['plaintext']);
    }

    /** Headers Sanctum treats as coming from the dashboard SPA (stateful session auth). */
    protected function spa(?Organization $organization = null): static
    {
        $headers = ['Origin' => 'http://localhost:3000', 'Accept' => 'application/json'];
        if ($organization !== null) {
            $headers['X-Organization-Id'] = $organization->id;
        }

        return $this->withHeaders($headers);
    }
}
