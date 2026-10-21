<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Tenancy\Domain\Models\Organization;

/**
 * Organization data other modules need, without exposing the Organization model.
 */
final class OrganizationProfiles
{
    /**
     * Seller data in the canonical Party array shape. The seller address is collected by the
     * onboarding wizard (Phase 11); until then it is absent and later validation reports it.
     *
     * @return array<string, mixed>
     */
    public function sellerSnapshot(string $organizationId): array
    {
        $organization = Organization::query()->findOrFail($organizationId);

        return [
            'name' => $organization->legal_name,
            'name_ar' => $organization->legal_name_ar,
            'vat_number' => $organization->vat_number,
            'commercial_registration' => $organization->commercial_registration,
            'other_id' => null,
            'other_id_scheme' => null,
            'address' => null,
        ];
    }
}
