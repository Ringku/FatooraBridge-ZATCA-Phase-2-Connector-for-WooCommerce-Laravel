<?php

namespace App\Modules\ComplianceEngine\Validation\BusinessRules;

use App\Modules\ComplianceEngine\Contracts\Canonical\Address;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;

/**
 * Shared helpers for business rule classes.
 */
trait RuleIssues
{
    private function error(string $code, string $field, string $message, string $solution, string $reference): ValidationIssue
    {
        return new ValidationIssue($code, $message, ValidationLayer::Business, ValidationIssue::ERROR, $field, $solution, 'internal', $reference);
    }

    private function warning(string $code, string $field, string $message, string $solution, string $reference): ValidationIssue
    {
        return new ValidationIssue($code, $message, ValidationLayer::Business, ValidationIssue::WARNING, $field, $solution, 'internal', $reference);
    }

    /**
     * Address fields that are missing, as [field suffix => label].
     *
     * @param  list<string>  $required  Address property names
     * @return array<string, string>
     */
    private function missingAddressFields(?Address $address, array $required): array
    {
        $labels = [
            'street' => 'street name',
            'buildingNumber' => 'building number',
            'district' => 'district',
            'city' => 'city',
            'postalCode' => 'postal code',
            'countryCode' => 'country code',
            'countrySubentity' => 'region',
        ];
        $fields = [
            'street' => 'street',
            'buildingNumber' => 'building_number',
            'district' => 'district',
            'city' => 'city',
            'postalCode' => 'postal_code',
            'countryCode' => 'country_code',
            'countrySubentity' => 'country_subentity',
        ];

        $missing = [];
        foreach ($required as $property) {
            if ($address === null || blank($address->{$property})) {
                $missing[$fields[$property]] = $labels[$property];
            }
        }

        return $missing;
    }
}
