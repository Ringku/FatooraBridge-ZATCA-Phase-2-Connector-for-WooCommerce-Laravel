<?php

namespace App\Modules\ZatcaGateway\Onboarding;

use App\Modules\ComplianceEngine\Contracts\Canonical\Address;
use App\Modules\ComplianceEngine\Contracts\Canonical\BillingReference;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Canonical\Party;
use App\Modules\Documents\Domain\Calculation\CalculationPolicy;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\Services\TotalsCalculator;
use App\Modules\Tenancy\Contracts\OrganizationProfiles;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The documents an EGS unit sends during compliance checks, built by the real calculation and
 * the merchant's own seller data, so the checks exercise exactly what production will send.
 *
 * Required set (Detailed Technical Guideline §3.3.4.2, register Z-ONB-01): per invoice kind
 * declared in the CSR (T = standard, S = simplified) one tax invoice, one debit note and one
 * credit note.
 */
final class ComplianceSamples
{
    public function __construct(
        private readonly OrganizationProfiles $organizations,
        private readonly TotalsCalculator $calculator,
    ) {}

    /** @return array<string, CanonicalDocument> keyed "<kind>-<type>", in sending order */
    public function for(string $organizationId, CsrSubject $subject, string $environment): array
    {
        $seller = Party::fromArray($this->organizations->sellerSnapshot($organizationId));
        $now = CarbonImmutable::now('Asia/Riyadh');
        $kinds = array_filter([
            InvoiceKind::Standard->value => $subject->issuesStandard() ? InvoiceKind::Standard : null,
            InvoiceKind::Simplified->value => $subject->issuesSimplified() ? InvoiceKind::Simplified : null,
        ]);

        $samples = [];
        foreach ($kinds as $kind) {
            $prefix = 'CMP-'.strtoupper(substr($kind->value, 0, 3)).'-'.$now->format('ymdHis');
            $invoiceNumber = "{$prefix}-INV";
            $buyer = $kind === InvoiceKind::Standard ? $this->sampleBuyer() : null;
            $reference = fn (string $reason) => [new BillingReference($invoiceNumber, $now->format('Y-m-d'), $reason)];

            $samples["{$kind->value}-invoice"] = $this->document(DocumentType::Invoice, $kind, $invoiceNumber, $seller, $buyer, $now, $environment, '2', '50.00');
            $samples["{$kind->value}-debit_note"] = $this->document(DocumentType::DebitNote, $kind, "{$prefix}-DN", $seller, $buyer, $now, $environment, '1', '10.00', $reference('Price adjustment'));
            $samples["{$kind->value}-credit_note"] = $this->document(DocumentType::CreditNote, $kind, "{$prefix}-CN", $seller, $buyer, $now, $environment, '1', '50.00', $reference('Returned item'));
        }

        return $samples;
    }

    /** @param  list<BillingReference>  $references */
    private function document(DocumentType $type, InvoiceKind $kind, string $number, Party $seller, ?Party $buyer, CarbonImmutable $now, string $environment, string $quantity, string $price, array $references = []): CanonicalDocument
    {
        $result = $this->calculator->calculate([
            new LineInput(name: 'Compliance check item', quantity: BigDecimal::of($quantity), unitPrice: BigDecimal::of($price), vatCategory: 'S', vatRate: BigDecimal::of('15')),
        ], [], CalculationPolicy::fromConfig());

        return new CanonicalDocument(
            id: (string) Str::uuid7(),
            type: $type,
            kind: $kind,
            number: $number,
            uuid: (string) Str::uuid(),
            issueDate: $now->format('Y-m-d'),
            issueTime: $now->format('H:i:s'),
            currency: 'SAR',
            taxCurrency: 'SAR',
            seller: $seller,
            buyer: $buyer,
            lines: $result->lines,
            allowanceCharges: $result->allowanceCharges,
            taxSubtotals: $result->taxSubtotals,
            totals: $result->totals,
            environment: $environment === 'production' ? 'live' : 'test',
            billingReferences: $references,
            supplyDate: $kind === InvoiceKind::Standard ? $now->format('Y-m-d') : null,
            payment: ['means_code' => '10'],
        );
    }

    /** A clearly fictitious business buyer (valid formats only) for standard samples. */
    private function sampleBuyer(): Party
    {
        return new Party(
            name: 'Compliance Check Buyer',
            vatNumber: '300000000000003',
            address: new Address('King Abdulaziz Road', '1111', '2222', 'Al Wurud', 'Riyadh', '12251', 'SA', 'Riyadh Region'),
        );
    }
}
