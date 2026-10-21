<?php

namespace App\Modules\Tenancy\Application\Actions;

use App\Models\User;
use App\Modules\Platform\Contracts\AuditLogger;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use App\Modules\Tenancy\Domain\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Creates an organization with the given user as its owner.
 */
final class CreateOrganization
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $owner, OrganizationType $type, string $legalName): Organization
    {
        $ownerRole = match ($type) {
            OrganizationType::Merchant => 'business_owner',
            OrganizationType::Agency => 'agency_owner',
            OrganizationType::Platform => 'super_admin',
        };

        return DB::transaction(function () use ($owner, $type, $legalName, $ownerRole) {
            $organization = Organization::create([
                'type' => $type,
                'legal_name' => $legalName,
                'status' => 'active',
            ]);
            $organization->users()->attach($owner->getKey(), ['status' => 'active', 'joined_at' => now()]);

            $this->tenant->run($organization->getKey(), function () use ($owner, $ownerRole, $organization, $type) {
                $owner->unsetRelation('roles')->assignRole($ownerRole);

                $this->audit->record(
                    action: 'organization.created',
                    resourceType: 'organization',
                    resourceId: $organization->getKey(),
                    after: ['type' => $type->value, 'legal_name' => $organization->legal_name, 'owner_role' => $ownerRole],
                    actorUserId: $owner->getKey(),
                );
            });
            $owner->unsetRelation('roles');

            return $organization;
        });
    }
}
