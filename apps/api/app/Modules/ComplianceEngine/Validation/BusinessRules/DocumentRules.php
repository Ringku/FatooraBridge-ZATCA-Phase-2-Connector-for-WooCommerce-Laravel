<?php

namespace App\Modules\ComplianceEngine\Validation\BusinessRules;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use Carbon\CarbonImmutable;

/**
 * Document-level requirements: dates, transaction flags, payment means, references, charges.
 */
final class DocumentRules implements BusinessRule
{
    use RuleIssues;

    /** Payment means codes accepted by the ZATCA SDK 3.0.8 rule BR-KSA-16 (UNTDID 4461 subset). */
    private const PAYMENT_MEANS_CODES = ['1', '10', '30', '42', '48'];

    public function __construct(private readonly string $saudiTimezone = 'Asia/Riyadh') {}

    public function check(CanonicalDocument $document): array
    {
        $issues = [];
        $flags = $document->flags;

        $today = CarbonImmutable::now($this->saudiTimezone)->format('Y-m-d');
        if ($document->issueDate > $today) {
            $issues[] = $this->error('ISSUE_DATE_IN_FUTURE', 'issue_date', 'The issue date cannot be later than today (Saudi Arabia time).', 'Use today\'s date or an earlier one.', 'XML Std v1.2 BR-KSA-04');
        }

        if ($document->type === DocumentType::Invoice && $document->kind === InvoiceKind::Standard && $document->supplyDate === null) {
            $issues[] = $this->error('SUPPLY_DATE_REQUIRED', 'supply_date', 'A standard tax invoice needs the supply date.', 'Send supply_date (the date goods or services were supplied).', 'XML Std v1.2 BR-KSA-15');
        }

        if ($flags->export && $flags->selfBilled) {
            $issues[] = $this->error('SELF_BILLED_EXPORT_NOT_ALLOWED', 'flags', 'Export invoices cannot be self-billed.', 'Remove one of the two flags.', 'XML Std v1.2 BR-KSA-07');
        }
        if ($document->kind === InvoiceKind::Simplified && ($flags->export || $flags->selfBilled)) {
            $issues[] = $this->error('SIMPLIFIED_FLAG_NOT_ALLOWED', 'flags', 'Simplified documents may only be flagged third party, nominal or summary.', 'Remove the export or self-billed flag.', 'XML Std v1.2 BR-KSA-31');
        }

        $meansCode = $document->payment['means_code'] ?? null;
        if ($meansCode !== null && ! in_array((string) $meansCode, self::PAYMENT_MEANS_CODES, true)) {
            $issues[] = $this->error('PAYMENT_MEANS_CODE_INVALID', 'payment.means_code', "Payment means code '{$meansCode}' is not accepted.", 'Use one of: '.implode(', ', self::PAYMENT_MEANS_CODES).' (UNTDID 4461).', 'XML Std v1.2 BR-KSA-16; ZATCA SDK 3.0.8');
        }

        if ($document->type !== DocumentType::Invoice) {
            if ($document->billingReferences === []) {
                $issues[] = $this->error('BILLING_REFERENCE_REQUIRED', 'billing_reference', 'Credit and debit notes must reference the original invoice.', 'Send the original invoice number.', 'XML Std v1.2 BR-KSA-56');
            }
            if (blank($document->billingReferences[0]->reason ?? null)) {
                $issues[] = $this->error('NOTE_REASON_REQUIRED', 'reason', 'Credit and debit notes need the reason for issuing them.', 'Send the reason, e.g. "Returned goods".', 'XML Std v1.2 BR-KSA-17');
            }
            if ($meansCode === null) {
                $issues[] = $this->error('PAYMENT_MEANS_REQUIRED', 'payment.means_code', 'Credit and debit notes need a payment means code to carry the reason.', 'Send payment.means_code.', 'XML Std v1.2 BR-KSA-17');
            }
        }

        foreach ($document->allowanceCharges as $i => $item) {
            if ($item->isCharge && (blank($item->reasonCode) || blank($item->reason))) {
                $issues[] = $this->error('CHARGE_REASON_REQUIRED', "allowance_charges.{$i}.reason_code", 'Each document-level charge needs a reason code (UNTDID 7161) and a reason.', 'Send reason_code and reason for the charge.', 'XML Std v1.2 BR-KSA-19, BR-KSA-21');
            }
        }

        $documentLevel = count($document->allowanceCharges);
        if ($documentLevel > 1) {
            $issues[] = $this->warning('SDK_MULTIPLE_ALLOWANCE_CHARGES', 'allowance_charges', 'The official ZATCA SDK 3.0.8 cannot evaluate documents with more than one document-level allowance or charge (its rule BR-O-03 fails with an internal error). The standard allows several.', 'Combine allowances and charges into one where possible until this is confirmed with ZATCA.', 'Register Z-SDK-01');
        }

        return $issues;
    }
}
