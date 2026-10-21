<?php

namespace App\Modules\Identity\Application\Actions;

use App\Models\User;
use App\Modules\Tenancy\Application\Actions\CreateOrganization;
use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use App\Modules\Tenancy\Domain\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Self-service sign-up: a user plus their first organization, owned by them.
 */
final class RegisterAccount
{
    public function __construct(private readonly CreateOrganization $createOrganization) {}

    /** @return array{user: User, organization: Organization} */
    public function handle(string $name, string $email, string $password, string $organizationName, OrganizationType $type, string $locale): array
    {
        return DB::transaction(function () use ($name, $email, $password, $organizationName, $type, $locale) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'locale' => $locale,
            ]);

            $organization = $this->createOrganization->handle($user, $type, $organizationName);

            return ['user' => $user, 'organization' => $organization];
        });
    }
}
