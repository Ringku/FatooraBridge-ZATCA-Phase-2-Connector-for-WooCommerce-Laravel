<?php

namespace App\Modules\ComplianceEngine\Validation\BusinessRules;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;

/**
 * Seller data required on every document (XML Implementation Standard v1.2 §13.3.1).
 */
final class SellerRules implements BusinessRule
{
    use RuleIssues;

    private const FIX = 'Complete your business profile in the onboarding wizard.';

    public function check(CanonicalDocument $document): array
    {
        $seller = $document->seller;
        $issues = [];

        if (blank($seller->vatNumber)) {
            $issues[] = $this->error('SELLER_VAT_NUMBER_REQUIRED', 'seller.vat_number', 'The seller VAT registration number is missing.', self::FIX, 'XML Std v1.2 BR-KSA-39');
        } elseif (preg_match('/^3\d{13}3$/', $seller->vatNumber) !== 1) {
            $issues[] = $this->error('SELLER_VAT_NUMBER_INVALID', 'seller.vat_number', 'The seller VAT number must have 15 digits and start and end with 3.', self::FIX, 'XML Std v1.2 BR-KSA-40');
        }

        if (blank($seller->commercialRegistration)) {
            $issues[] = $this->error('SELLER_IDENTIFICATION_REQUIRED', 'seller.commercial_registration', 'The seller identification (commercial registration number) is missing.', self::FIX, 'XML Std v1.2 BR-KSA-08');
        } elseif (preg_match('/^[A-Za-z0-9]+$/', $seller->commercialRegistration) !== 1) {
            $issues[] = $this->error('SELLER_IDENTIFICATION_INVALID', 'seller.commercial_registration', 'The seller identification may contain letters and digits only.', self::FIX, 'XML Std v1.2 BR-KSA-08');
        }

        foreach ($this->missingAddressFields($seller->address, ['street', 'buildingNumber', 'district', 'city', 'postalCode', 'countryCode']) as $field => $label) {
            $issues[] = $this->error('SELLER_ADDRESS_INCOMPLETE', "seller.address.{$field}", "The seller address has no {$label}.", self::FIX, 'XML Std v1.2 BR-KSA-09');
        }

        $address = $seller->address;
        if (filled($address?->buildingNumber) && preg_match('/^\d{4}$/', $address->buildingNumber) !== 1) {
            $issues[] = $this->error('SELLER_BUILDING_NUMBER_INVALID', 'seller.address.building_number', 'The seller building number must be exactly 4 digits.', self::FIX, 'XML Std v1.2 BR-KSA-37');
        }
        if (filled($address?->postalCode) && preg_match('/^\d{5}$/', $address->postalCode) !== 1) {
            $issues[] = $this->error('SELLER_POSTAL_CODE_INVALID', 'seller.address.postal_code', 'The seller postal code must be exactly 5 digits.', self::FIX, 'XML Std v1.2 BR-KSA-66');
        }

        return $issues;
    }
}
