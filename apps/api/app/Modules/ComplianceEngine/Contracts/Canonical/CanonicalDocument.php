<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

use Brick\Math\BigDecimal;

/**
 * The single source of truth for one invoice, credit note or debit note.
 *
 * XML (Phase 5), hashing/signing (Phase 7) and the QR code (Phase 8) are all derived from
 * this object, so they can never disagree. Once a document exists it is rebuilt from the
 * stored record, never from client input.
 */
final readonly class CanonicalDocument
{
    /**
     * @param  list<CanonicalLine>  $lines
     * @param  list<CanonicalAllowanceCharge>  $allowanceCharges
     * @param  list<TaxSubtotal>  $taxSubtotals
     * @param  list<BillingReference>  $billingReferences
     * @param  array<string, mixed>|null  $payment
     */
    public function __construct(
        public string $id,
        public DocumentType $type,
        public InvoiceKind $kind,
        public string $number,
        public string $uuid,
        public string $issueDate,
        public string $issueTime,
        public string $currency,
        public string $taxCurrency,
        public Party $seller,
        public ?Party $buyer,
        public array $lines,
        public array $allowanceCharges,
        public array $taxSubtotals,
        public DocumentTotals $totals,
        public string $environment,
        public array $billingReferences = [],
        public ?string $supplyDate = null,
        public ?BigDecimal $exchangeRate = null,
        public ?array $payment = null,
        public TransactionFlags $flags = new TransactionFlags,
    ) {}
}
