<?php

namespace App\Modules\ComplianceEngine\Xml\Mappers;

use App\Modules\ComplianceEngine\Contracts\Canonical\Address;
use App\Modules\ComplianceEngine\Contracts\Canonical\BillingReference;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalAllowanceCharge;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalLine;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\Party;
use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\UblMapper;
use App\Modules\ComplianceEngine\Xml\UblNode;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * ZATCA Electronic Invoice XML Implementation Standard v1.2 (2023-05-19).
 *
 * Rule ids in comments refer to that standard (archived in docs/zatca-sources). Element
 * order follows the UBL 2.1 Invoice schema, which the standard adopts (§7.4, §12) and
 * which XSD validation enforces (Phase 6). Items marked Z-* are still open in
 * docs/architecture/10-zatca-verification-register.md.
 */
final class ZatcaUblMapperV1_2 implements UblMapper
{
    public const KEY = 'zatca-ubl-1.2';

    private const PROFILE_ID = 'reporting:1.0';          // BR-KSA-EN16931-01

    private const TAX_CURRENCY = 'SAR';                  // BR-KSA-EN16931-02, BR-KSA-68

    private const TAX_SCHEME = 'VAT';

    private const TYPE_CODES = [                         // §11.2.1
        'invoice' => '388',
        'credit_note' => '381',
        'debit_note' => '383',
    ];

    private const SUBTYPES = [                           // BR-KSA-06 positions 1-2
        'standard' => '01',
        'simplified' => '02',
    ];

    /** Seller identification scheme for the commercial registration (BR-KSA-08). */
    private const SELLER_ID_SCHEME = 'CRN';

    /** UNTDID 5189 code 95 "Discount", as in the §9.3 example. */
    private const LINE_DISCOUNT_REASON_CODE = '95';

    private const LINE_DISCOUNT_REASON = 'Discount';

    /** ICV/PIH document reference ids and attachment mime type: register item Z-XML-07. */
    private const ICV_ID = 'ICV';

    private const PIH_ID = 'PIH';

    private const PIH_MIME_CODE = 'text/plain';

    public function __construct(private readonly string $defaultUnitCode = 'PCE') {}

    public function key(): string
    {
        return self::KEY;
    }

    public function map(CanonicalDocument $document, ChainContext $chain): UblNode
    {
        $currency = $document->currency;

        return UblNode::root('Invoice', [   // §11.2.1: message type is Invoice for all documents
            UblNode::cbc('ProfileID', self::PROFILE_ID),
            UblNode::cbc('ID', $document->number),
            UblNode::cbc('UUID', $document->uuid),                                    // BR-KSA-03
            UblNode::cbc('IssueDate', $document->issueDate),                          // BR-KSA-F-01
            UblNode::cbc('IssueTime', $document->issueTime),                          // BR-KSA-70
            UblNode::cbc('InvoiceTypeCode', self::TYPE_CODES[$document->type->value], ['name' => $this->transactionCode($document)]),
            UblNode::cbc('DocumentCurrencyCode', $currency),
            UblNode::cbc('TaxCurrencyCode', self::TAX_CURRENCY),
            ...array_map($this->billingReference(...), $document->billingReferences),  // BR-KSA-56
            UblNode::cac('AdditionalDocumentReference', [                             // KSA-16, BR-KSA-33/34
                UblNode::cbc('ID', self::ICV_ID),
                UblNode::cbc('UUID', (string) $chain->invoiceCounter),
            ]),
            UblNode::cac('AdditionalDocumentReference', [                             // KSA-13, BR-KSA-26/61
                UblNode::cbc('ID', self::PIH_ID),
                UblNode::cac('Attachment', [
                    UblNode::cbc('EmbeddedDocumentBinaryObject', $chain->previousInvoiceHash, ['mimeCode' => self::PIH_MIME_CODE]),
                ]),
            ]),
            UblNode::requiredCac('AccountingSupplierParty', [$this->party($document->seller, isSeller: true)]),
            // Required by the UBL schema even for a simplified invoice without buyer data.
            UblNode::requiredCac('AccountingCustomerParty', [$document->buyer === null ? null : $this->party($document->buyer, isSeller: false)]),
            UblNode::cac('Delivery', [UblNode::cbc('ActualDeliveryDate', $document->supplyDate)]), // KSA-5, BR-KSA-15
            $this->paymentMeans($document),
            ...array_map(fn (CanonicalAllowanceCharge $item) => $this->documentAllowanceCharge($item, $currency), $document->allowanceCharges),
            // Two tax totals: one in SAR without breakdown, one with the breakdown (BR-KSA-EN16931-08/09).
            UblNode::cac('TaxTotal', [
                UblNode::cbc('TaxAmount', $this->amount($this->taxInTaxCurrency($document)), ['currencyID' => self::TAX_CURRENCY]),
            ]),
            UblNode::cac('TaxTotal', [
                UblNode::cbc('TaxAmount', $this->amount($document->totals->tax), ['currencyID' => $currency]),
                ...array_map(fn (TaxSubtotal $subtotal) => $this->taxSubtotal($subtotal, $currency), $document->taxSubtotals),
            ]),
            UblNode::cac('LegalMonetaryTotal', [                                      // §9.2
                UblNode::cbc('LineExtensionAmount', $this->amount($document->totals->lineExtension), ['currencyID' => $currency]),
                UblNode::cbc('TaxExclusiveAmount', $this->amount($document->totals->taxExclusive), ['currencyID' => $currency]),
                UblNode::cbc('TaxInclusiveAmount', $this->amount($document->totals->taxInclusive), ['currencyID' => $currency]),
                UblNode::cbc('AllowanceTotalAmount', $this->amount($document->totals->allowances), ['currencyID' => $currency]),
                $document->totals->charges->isPositive() ? UblNode::cbc('ChargeTotalAmount', $this->amount($document->totals->charges), ['currencyID' => $currency]) : null,
                $document->totals->prepaid->isPositive() ? UblNode::cbc('PrepaidAmount', $this->amount($document->totals->prepaid), ['currencyID' => $currency]) : null,
                UblNode::cbc('PayableAmount', $this->amount($document->totals->payable), ['currencyID' => $currency]),
            ]),
            ...array_map(fn (CanonicalLine $line) => $this->line($line, $currency), $document->lines),
        ]);
    }

    /** KSA-2 "NNPNESB": subtype, then third party, nominal, export, summary, self-billed (BR-KSA-06). */
    private function transactionCode(CanonicalDocument $document): string
    {
        $flags = $document->flags;

        return self::SUBTYPES[$document->kind->value]
            .(int) $flags->thirdParty
            .(int) $flags->nominal
            .(int) $flags->export
            .(int) $flags->summary
            .(int) $flags->selfBilled;
    }

    private function billingReference(BillingReference $reference): ?UblNode
    {
        return UblNode::cac('BillingReference', [
            UblNode::cac('InvoiceDocumentReference', [
                UblNode::cbc('ID', $reference->number),
                UblNode::cbc('IssueDate', $reference->issueDate),
            ]),
        ]);
    }

    private function party(Party $party, bool $isSeller): ?UblNode
    {
        $identification = $isSeller
            ? UblNode::cbc('ID', $party->commercialRegistration, ['schemeID' => self::SELLER_ID_SCHEME])
            : ($party->otherId === null ? null : UblNode::cbc('ID', $party->otherId, ['schemeID' => (string) $party->otherIdScheme]));  // BR-KSA-14

        return UblNode::cac('Party', [
            UblNode::cac('PartyIdentification', [$identification]),
            $party->address === null ? null : $this->postalAddress($party->address),
            $party->vatNumber === null ? null : UblNode::cac('PartyTaxScheme', [
                UblNode::cbc('CompanyID', $party->vatNumber),                         // BT-31 / BT-48
                UblNode::cac('TaxScheme', [UblNode::cbc('ID', self::TAX_SCHEME)]),
            ]),
            UblNode::cac('PartyLegalEntity', [UblNode::cbc('RegistrationName', $party->name)]),
        ]);
    }

    /** BR-KSA-09/10/63: street, building number, district, city, postal code, country. */
    private function postalAddress(Address $address): ?UblNode
    {
        return UblNode::cac('PostalAddress', [
            UblNode::cbc('StreetName', $address->street),
            UblNode::cbc('BuildingNumber', $address->buildingNumber),
            UblNode::cbc('PlotIdentification', $address->additionalNumber),          // Z-XML-07
            UblNode::cbc('CitySubdivisionName', $address->district),
            UblNode::cbc('CityName', $address->city),
            UblNode::cbc('PostalZone', $address->postalCode),
            UblNode::cbc('CountrySubentity', $address->countrySubentity),           // required by SDK 3.0.8 BR-KSA-10
            UblNode::cac('Country', [UblNode::cbc('IdentificationCode', $address->countryCode)]),
        ]);
    }

    /** Payment means code (BT-81) and, for credit/debit notes, the reason (KSA-10) in InstructionNote. */
    private function paymentMeans(CanonicalDocument $document): ?UblNode
    {
        $meansCode = $document->payment['means_code'] ?? null;
        if ($meansCode === null) {
            return null;
        }

        $reason = $document->type === DocumentType::Invoice ? null : ($document->billingReferences[0]->reason ?? null);

        return UblNode::cac('PaymentMeans', [
            UblNode::cbc('PaymentMeansCode', $meansCode),
            UblNode::cbc('InstructionNote', $reason),
        ]);
    }

    private function documentAllowanceCharge(CanonicalAllowanceCharge $item, string $currency): ?UblNode
    {
        return UblNode::cac('AllowanceCharge', [
            UblNode::cbc('ChargeIndicator', $item->isCharge ? 'true' : 'false'),     // BR-KSA-F-02
            UblNode::cbc('AllowanceChargeReasonCode', $item->reasonCode),
            UblNode::cbc('AllowanceChargeReason', $item->reason),
            UblNode::cbc('Amount', $this->amount($item->amount), ['currencyID' => $currency]),
            $this->taxCategory('TaxCategory', $item->vatCategory, $item->vatRate, includeRate: true),  // §8.3: rate for all categories
        ]);
    }

    private function taxSubtotal(TaxSubtotal $subtotal, string $currency): ?UblNode
    {
        return UblNode::cac('TaxSubtotal', [
            UblNode::cbc('TaxableAmount', $this->amount($subtotal->taxableAmount), ['currencyID' => $currency]),
            UblNode::cbc('TaxAmount', $this->amount($subtotal->taxAmount), ['currencyID' => $currency]),
            $this->taxCategory('TaxCategory', $subtotal->category, $subtotal->rate, includeRate: true, exemptionCode: $subtotal->exemptionReasonCode, exemptionText: $subtotal->exemptionReasonText),
        ]);
    }

    private function line(CanonicalLine $line, string $currency): ?UblNode
    {
        return UblNode::cac('InvoiceLine', [
            UblNode::cbc('ID', $line->lineNo),
            UblNode::cbc('InvoicedQuantity', $this->plain($line->quantity), ['unitCode' => $line->unitCode ?? $this->defaultUnitCode]),
            UblNode::cbc('LineExtensionAmount', $this->amount($line->netAmount), ['currencyID' => $currency]),
            $line->discount->isPositive() ? UblNode::cac('AllowanceCharge', [   // BT-136
                UblNode::cbc('ChargeIndicator', 'false'),
                UblNode::cbc('AllowanceChargeReasonCode', self::LINE_DISCOUNT_REASON_CODE),
                UblNode::cbc('AllowanceChargeReason', self::LINE_DISCOUNT_REASON),
                UblNode::cbc('Amount', $this->amount($line->discount), ['currencyID' => $currency]),
            ]) : null,
            UblNode::cac('TaxTotal', [
                UblNode::cbc('TaxAmount', $this->amount($line->vatAmount), ['currencyID' => $currency]),         // KSA-11
                UblNode::cbc('RoundingAmount', $this->amount($line->totalInclVat), ['currencyID' => $currency]), // KSA-12, BR-KSA-50
            ]),
            UblNode::cac('Item', [
                UblNode::cbc('Name', $line->name),
                // §8.2: the rate is given for every category except O (BR-KSA-12).
                $this->taxCategory('ClassifiedTaxCategory', $line->vatCategory, $line->vatRate, includeRate: $line->vatCategory !== 'O'),
            ]),
            UblNode::cac('Price', [UblNode::cbc('PriceAmount', $this->plain($line->unitPrice), ['currencyID' => $currency])]),
        ]);
    }

    private function taxCategory(string $element, string $category, BigDecimal $rate, bool $includeRate, ?string $exemptionCode = null, ?string $exemptionText = null): ?UblNode
    {
        return UblNode::cac($element, [
            UblNode::cbc('ID', $category),
            $includeRate ? UblNode::cbc('Percent', $this->percent($rate)) : null,     // BR-KSA-DEC-02
            UblNode::cbc('TaxExemptionReasonCode', $exemptionCode),                  // BR-KSA-CL-04
            UblNode::cbc('TaxExemptionReason', $exemptionText),                      // BR-KSA-83
            UblNode::cac('TaxScheme', [UblNode::cbc('ID', self::TAX_SCHEME)]),
        ]);
    }

    /** BT-111: total VAT in SAR. Half-up to two decimals (§10). */
    private function taxInTaxCurrency(CanonicalDocument $document): BigDecimal
    {
        if ($document->currency === self::TAX_CURRENCY || $document->exchangeRate === null) {
            return $document->totals->tax;
        }

        return $document->totals->tax->multipliedBy($document->exchangeRate)->toScale(2, RoundingMode::HalfUp);
    }

    private function amount(BigDecimal $value): string
    {
        return (string) $value->toScale(2, RoundingMode::Unnecessary);
    }

    private function percent(BigDecimal $value): string
    {
        return (string) $value->toScale(2, RoundingMode::Unnecessary);
    }

    /** Quantities and prices without meaningless trailing zeros (2.000000 -> 2). */
    private function plain(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }
}
