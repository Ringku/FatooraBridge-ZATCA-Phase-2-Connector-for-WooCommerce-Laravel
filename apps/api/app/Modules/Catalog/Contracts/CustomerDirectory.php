<?php

namespace App\Modules\Catalog\Contracts;

use App\Modules\Catalog\Domain\Models\Customer;

/**
 * Read access to the current organization's customers for other modules.
 */
final class CustomerDirectory
{
    /**
     * Buyer data in the canonical Party array shape, or null when the customer does not
     * exist in the current organization.
     *
     * @return array<string, mixed>|null
     */
    public function buyerSnapshot(string $customerId): ?array
    {
        $customer = Customer::query()->find($customerId);
        if ($customer === null) {
            return null;
        }

        return [
            'name' => $customer->name,
            'name_ar' => $customer->name_ar,
            'vat_number' => $customer->vat_number,
            'commercial_registration' => null,
            'other_id' => $customer->other_id,
            'other_id_scheme' => $customer->other_id_scheme,
            'address' => [
                'street' => $customer->street,
                'building_number' => $customer->building_number,
                'additional_number' => $customer->additional_number,
                'district' => $customer->district,
                'city' => $customer->city,
                'postal_code' => $customer->postal_code,
                'country_code' => $customer->country_code,
                'country_subentity' => $customer->country_subentity,
            ],
        ];
    }
}
