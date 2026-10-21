<?php

namespace App\Modules\Documents\Domain\Services;

use App\Modules\ComplianceEngine\Contracts\Canonical\BillingReference;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalAllowanceCharge;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalLine;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentTotals;
use App\Modules\ComplianceEngine\Contracts\Canonical\Party;
use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Models\DocumentAllowanceCharge;
use App\Modules\Documents\Domain\Models\DocumentLine;
use App\Modules\Documents\Domain\Models\DocumentReference;
use Brick\Math\BigDecimal;

/**
 * Rebuilds the canonical document from the stored record. Everything downstream (XML,
 * hash, QR) reads this, never the original request.
 */
final class CanonicalDocumentFactory
{
    public function fromModel(Document $document): CanonicalDocument
    {
        $document->loadMissing(['lines', 'allowanceCharges', 'references']);

        return new CanonicalDocument(
            id: $document->id,
            type: $document->document_type,
            kind: $document->invoice_kind,
            number: $document->number,
            uuid: $document->zatca_uuid,
            issueDate: $document->issue_date->format('Y-m-d'),
            issueTime: $document->issue_time,
            currency: $document->currency,
            taxCurrency: $document->tax_currency,
            seller: Party::fromArray($document->seller_snapshot),
            buyer: $document->buyer_snapshot === null ? null : Party::fromArray($document->buyer_snapshot),
            lines: $document->lines->map(fn (DocumentLine $line) => new CanonicalLine(
                lineNo: $line->line_no,
                name: $line->name,
                quantity: BigDecimal::of($line->quantity),
                unitPrice: BigDecimal::of($line->unit_price),
                discount: BigDecimal::of($line->line_discount),
                netAmount: BigDecimal::of($line->line_extension),
                vatCategory: $line->vat_category,
                vatRate: BigDecimal::of($line->vat_rate),
                vatAmount: BigDecimal::of($line->vat_amount),
                totalInclVat: BigDecimal::of($line->line_total_incl_vat),
                nameAr: $line->name_ar,
                unitCode: $line->unit_code,
                exemptionReasonCode: $line->exemption_reason_code,
                exemptionReasonText: $line->exemption_reason_text,
                productId: $line->product_id,
            ))->values()->all(),
            allowanceCharges: $document->allowanceCharges->map(fn (DocumentAllowanceCharge $item) => new CanonicalAllowanceCharge(
                isCharge: $item->is_charge,
                amount: BigDecimal::of($item->amount),
                vatCategory: $item->vat_category,
                vatRate: BigDecimal::of($item->vat_rate),
                vatAmount: BigDecimal::of($item->vat_amount),
                reason: $item->reason,
                reasonCode: $item->reason_code,
            ))->values()->all(),
            taxSubtotals: array_map(TaxSubtotal::fromArray(...), $document->tax_breakdown),
            totals: new DocumentTotals(
                lineExtension: BigDecimal::of($document->total_line_extension),
                allowances: BigDecimal::of($document->total_allowances),
                charges: BigDecimal::of($document->total_charges),
                taxExclusive: BigDecimal::of($document->total_excl_vat),
                tax: BigDecimal::of($document->total_vat),
                taxInclusive: BigDecimal::of($document->total_incl_vat),
                prepaid: BigDecimal::of($document->prepaid_amount),
                payable: BigDecimal::of($document->payable_amount),
            ),
            environment: $document->environment,
            billingReferences: $document->references->map(fn (DocumentReference $reference) => new BillingReference(
                number: $reference->referenced_number,
                issueDate: $reference->referenced_issue_date?->format('Y-m-d'),
                reason: $reference->reason,
                reasonCode: $reference->reason_code,
            ))->values()->all(),
            supplyDate: $document->supply_date?->format('Y-m-d'),
            exchangeRate: $document->exchange_rate === null ? null : BigDecimal::of($document->exchange_rate),
            payment: $document->payment,
        );
    }
}
