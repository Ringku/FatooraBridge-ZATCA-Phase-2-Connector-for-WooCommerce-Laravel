<?php

namespace App\Modules\ZatcaGateway\Onboarding;

/**
 * The CSR inputs of one EGS unit (Detailed Technical Guideline §3.3.3.1; Security Features
 * standard v1.2 Table 1). All fields are mandatory.
 */
final readonly class CsrSubject
{
    public function __construct(
        /** Unique name or asset tracking number of the unit. */
        public string $commonName,
        /** "1-<solution provider>|2-<model or version>|3-<serial number>". */
        public string $serialNumber,
        /** VAT (or group VAT) registration number. */
        public string $organizationIdentifier,
        /** Branch name; for VAT groups the member's 10-digit TIN. */
        public string $organizationUnit,
        public string $organizationName,
        public string $countryCode,
        /** Functionality map "TSXY" in 0/1, e.g. 1100. */
        public string $invoiceType,
        /** Preferably the National Address short address. */
        public string $location,
        public string $industry,
    ) {}

    /**
     * Problems with the inputs, as field => message. Empty when the subject can be used.
     *
     * @return array<string, string>
     */
    public function problems(): array
    {
        $problems = [];
        foreach (['commonName', 'serialNumber', 'organizationUnit', 'organizationName', 'location', 'industry'] as $field) {
            if (trim($this->{$field}) === '') {
                $problems[$field] = 'All CSR fields are mandatory.';
            }
        }
        if (preg_match('/^3\d{13}3$/', $this->organizationIdentifier) !== 1) {
            $problems['organizationIdentifier'] = 'The VAT registration number must be 15 digits, starting and ending with 3.';
        } elseif ($this->isVatGroup() && preg_match('/^\d{10}$/', $this->organizationUnit) !== 1) {
            $problems['organizationUnit'] = 'For a VAT group (11th digit of the VAT number is 1) this must be the member\'s 10-digit TIN.';
        }
        if (preg_match('/^1-[^|]+\|2-[^|]+\|3-[^|]+$/', $this->serialNumber) !== 1) {
            $problems['serialNumber'] = 'The EGS serial number must have the format 1-...|2-...|3-....';
        }
        if (preg_match('/^[A-Z]{2}$/', $this->countryCode) !== 1) {
            $problems['countryCode'] = 'The country must be an ISO 3166 alpha-2 code.';
        }
        // X and Y are reserved for future use and must be 0 for now.
        if (preg_match('/^[01]{2}00$/', $this->invoiceType) !== 1 || $this->invoiceType === '0000') {
            $problems['invoiceType'] = 'The invoice type must be 1000, 0100 or 1100.';
        }

        return $problems;
    }

    public function isVatGroup(): bool
    {
        return ($this->organizationIdentifier[10] ?? null) === '1';
    }

    public function issuesStandard(): bool
    {
        return $this->invoiceType[0] === '1';
    }

    public function issuesSimplified(): bool
    {
        return $this->invoiceType[1] === '1';
    }
}
