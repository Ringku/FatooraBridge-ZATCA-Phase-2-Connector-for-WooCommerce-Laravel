<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Tenancy\Domain\Models\Organization;

/**
 * Organization data other modules need, without exposing the Organization model.
 */
final class OrganizationProfiles
{
    /**
     * Seller data in the canonical Party array shape. Missing profile data is passed through
     * as null so validation can report exactly what to complete.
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
            'address' => [
                'street' => $organization->street,
                'building_number' => $organization->building_number,
                'additional_number' => $organization->additional_number,
                'district' => $organization->district,
                'city' => $organization->city,
                'postal_code' => $organization->postal_code,
                'country_code' => $organization->country_code,
                'country_subentity' => $organization->country_subentity,
            ],
        ];
    }
}
