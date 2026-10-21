<?php

namespace App\Modules\ComplianceEngine\Validation\BusinessRules;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;

/**
 * Buyer data for standard (B2B) documents and their notes, KSA-2 subtype 01.
 */
final class BuyerRules implements BusinessRule
{
    use RuleIssues;

    /** BR-KSA-14: allowed buyer identification schemes. */
    private const OTHER_ID_SCHEMES = ['TIN', 'CRN', 'MOM', 'MLS', '700', 'SAG', 'NAT', 'GCC', 'IQA', 'PAS', 'OTH'];

    public function check(CanonicalDocument $document): array
    {
        $buyer = $document->buyer;
        $issues = [];

        if ($buyer?->otherId !== null && ! in_array($buyer->otherIdScheme, self::OTHER_ID_SCHEMES, true)) {
            $issues[] = $this->error('BUYER_ID_SCHEME_INVALID', 'customer.other_id_scheme', 'The buyer identification scheme is not one ZATCA accepts.', 'Use one of: '.implode(', ', self::OTHER_ID_SCHEMES).'.', 'XML Std v1.2 BR-KSA-14');
        }
        if ($buyer?->otherId !== null && preg_match('/^[A-Za-z0-9]+$/', $buyer->otherId) !== 1) {
            $issues[] = $this->error('BUYER_ID_INVALID', 'customer.other_id', 'The buyer identification may contain letters and digits only.', 'Remove spaces and symbols from other_id.', 'XML Std v1.2 BR-KSA-14');
        }
        if (filled($buyer?->vatNumber) && ! $document->flags->export && preg_match('/^3\d{13}3$/', $buyer->vatNumber) !== 1) {
            $issues[] = $this->error('BUYER_VAT_NUMBER_INVALID', 'customer.vat_number', 'The buyer VAT number must have 15 digits and start and end with 3.', 'Correct the VAT number or send other_id instead.', 'XML Std v1.2 BR-KSA-44');
        }
        if (filled($buyer?->vatNumber) && $document->flags->export) {
            $issues[] = $this->error('BUYER_VAT_NUMBER_NOT_ALLOWED', 'customer.vat_number', 'An export invoice must not carry a buyer VAT number.', 'Remove vat_number for foreign buyers.', 'XML Std v1.2 BR-KSA-46');
        }

        if ($document->kind !== InvoiceKind::Standard) {
            return $issues;
        }

        if ($buyer === null || blank($buyer->name)) {
            return [...$issues, $this->error('BUYER_NAME_REQUIRED', 'customer.name', 'Standard (B2B) documents need the buyer name.', 'Send customer.name or a customer_id.', 'XML Std v1.2 BR-KSA-42')];
        }

        if (blank($buyer->vatNumber) && blank($buyer->otherId)) {
            $issues[] = $this->error('BUYER_IDENTIFICATION_REQUIRED', 'customer.vat_number', 'Standard documents need the buyer VAT number, or another buyer identification when the buyer is not VAT registered.', 'Send customer.vat_number, or customer.other_id with other_id_scheme.', 'XML Std v1.2 BR-KSA-81');
        }

        // The text requires street, city, postal code and country (BR-KSA-10); the official
        // SDK 3.0.8 schematron also requires district and region (register item Z-SDK-04).
        foreach ($this->missingAddressFields($buyer->address, ['street', 'city', 'postalCode', 'countryCode', 'district', 'countrySubentity']) as $field => $label) {
            $issues[] = $this->error('BUYER_ADDRESS_INCOMPLETE', "customer.address.{$field}", "The buyer address has no {$label}.", "Send customer.address.{$field}.", 'XML Std v1.2 BR-KSA-10; ZATCA SDK 3.0.8');
        }

        $address = $buyer->address;
        if ($address?->countryCode === 'SA') {
            if (blank($address->buildingNumber)) {
                $issues[] = $this->error('BUYER_ADDRESS_INCOMPLETE', 'customer.address.building_number', 'A Saudi buyer address needs the building number.', 'Send customer.address.building_number.', 'XML Std v1.2 BR-KSA-63');
            }
            if (filled($address->postalCode) && preg_match('/^\d{5}$/', $address->postalCode) !== 1) {
                $issues[] = $this->error('BUYER_POSTAL_CODE_INVALID', 'customer.address.postal_code', 'A Saudi buyer postal code must be exactly 5 digits.', 'Correct customer.address.postal_code.', 'XML Std v1.2 BR-KSA-67');
            }
        }

        return $issues;
    }
}
