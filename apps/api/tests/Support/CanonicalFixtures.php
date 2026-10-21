<?php

namespace Tests\Support;

use App\Modules\ComplianceEngine\Contracts\Canonical\Address;
use App\Modules\ComplianceEngine\Contracts\Canonical\BillingReference;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Canonical\Party;
use App\Modules\ComplianceEngine\Contracts\Canonical\TransactionFlags;
use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\CalculationPolicy;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\Calculation\VatStrategy;
use App\Modules\Documents\Domain\Services\TotalsCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Canonical documents for the XML golden corpus. Totals come from the real calculator so
 * the corpus also guards the calculation rules. Ids are fixed so output is reproducible.
 */
final class CanonicalFixtures
{
    /** @return array<string, CanonicalDocument> */
    public static function all(): array
    {
        return [
            'simplified-basic' => self::simplifiedBasic(),
            'standard-b2b-full' => self::standardB2bFull(),
            'mixed-vat-categories' => self::mixedVatCategories(),
            'foreign-currency' => self::foreignCurrency(),
            'credit-note-simplified' => self::creditNote(),
            'debit-note-standard' => self::debitNote(),
            'arabic-and-special-characters' => self::arabicAndSpecialCharacters(),
        ];
    }

    public static function seller(): Party
    {
        return new Party(
            name: 'Fatoora Bridge Test Trading Co.',
            vatNumber: '399999999900003',
            commercialRegistration: '1010010000',
            address: new Address('King Fahd Road', '1234', '5678', 'Al Olaya', 'Riyadh', '12211', 'SA'),
        );
    }

    public static function businessBuyer(): Party
    {
        return new Party(
            name: 'Buyer Industries LLC',
            vatNumber: '300000000000003',
            address: new Address('Prince Sultan Street', '4321', '8765', 'Al Rawdah', 'Jeddah', '23431', 'SA'),
        );
    }

    public static function simplifiedBasic(): CanonicalDocument
    {
        return self::document('SIM-0001', DocumentType::Invoice, InvoiceKind::Simplified, [
            self::line('Coffee beans 1kg', '2', '45.50'),
        ], payment: ['means_code' => '10']);
    }

    public static function standardB2bFull(): CanonicalDocument
    {
        return self::document('INV-2026-0001', DocumentType::Invoice, InvoiceKind::Standard, [
            self::line('Office chair', '4', '350.00', discount: '100.00', unitCode: 'PCE'),
            self::line('Assembly service', '1.5', '120.00', unitCode: 'HUR'),
        ], allowanceCharges: [
            new AllowanceChargeInput(false, BigDecimal::of('50.00'), 'S', BigDecimal::of('15'), 'Loyalty discount', '95'),
            new AllowanceChargeInput(true, BigDecimal::of('30.00'), 'S', BigDecimal::of('15'), 'Freight', 'FC'),
        ], buyer: self::businessBuyer(), supplyDate: '2026-10-20', payment: ['means_code' => '30']);
    }

    public static function mixedVatCategories(): CanonicalDocument
    {
        return self::document('INV-2026-0002', DocumentType::Invoice, InvoiceKind::Standard, [
            self::line('Standard item', '1', '100.00'),
            self::line('Exported goods', '2', '250.00', category: 'Z', rate: '0', exemptionCode: 'VATEX-SA-32', exemptionText: 'Export of goods'),
            self::line('Life insurance', '1', '80.00', category: 'E', rate: '0', exemptionCode: 'VATEX-SA-29-7', exemptionText: 'Life insurance services mentioned in Article 29 of the VAT Regulations'),
            self::line('Out of scope fee', '1', '20.00', category: 'O', rate: '0', exemptionCode: 'VATEX-SA-OOS', exemptionText: 'Government fee collected on behalf of authority'),
        ], buyer: self::businessBuyer(), supplyDate: '2026-10-21', payment: ['means_code' => '42']);
    }

    public static function foreignCurrency(): CanonicalDocument
    {
        return self::document('INV-USD-0001', DocumentType::Invoice, InvoiceKind::Standard, [
            self::line('Consulting', '10', '99.99'),
        ], buyer: self::businessBuyer(), supplyDate: '2026-10-21', payment: ['means_code' => '30'], currency: 'USD', exchangeRate: '3.75');
    }

    public static function creditNote(): CanonicalDocument
    {
        return self::document('CN-0001', DocumentType::CreditNote, InvoiceKind::Simplified, [
            self::line('Coffee beans 1kg (returned)', '1', '45.50'),
        ], references: [new BillingReference('SIM-0001', '2026-10-20', 'Returned goods')], payment: ['means_code' => '10']);
    }

    public static function debitNote(): CanonicalDocument
    {
        return self::document('DN-0001', DocumentType::DebitNote, InvoiceKind::Standard, [
            self::line('Price adjustment', '1', '200.00'),
        ], buyer: self::businessBuyer(), supplyDate: '2026-10-20', references: [new BillingReference('INV-2026-0001', '2026-10-21', 'Price increase as per contract')], payment: ['means_code' => '30']);
    }

    public static function arabicAndSpecialCharacters(): CanonicalDocument
    {
        $seller = self::seller();

        return self::document('SIM-AR-0001', DocumentType::Invoice, InvoiceKind::Simplified, [
            self::line('قهوة عربية & هيل <500g>', '3', '12.25'),
            self::line('"Quoted" item \'single\'', '1', '9.99'),
        ], seller: new Party('شركة جسر الفاتورة للتجارة', vatNumber: $seller->vatNumber, commercialRegistration: $seller->commercialRegistration, address: $seller->address), payment: ['means_code' => '10'], flags: new TransactionFlags(summary: true));
    }

    /**
     * @param  list<LineInput>  $lines
     * @param  list<AllowanceChargeInput>  $allowanceCharges
     * @param  list<BillingReference>  $references
     * @param  array<string, mixed>|null  $payment
     */
    private static function document(
        string $number,
        DocumentType $type,
        InvoiceKind $kind,
        array $lines,
        array $allowanceCharges = [],
        ?Party $buyer = null,
        ?string $supplyDate = null,
        array $references = [],
        ?array $payment = null,
        string $currency = 'SAR',
        ?string $exchangeRate = null,
        ?Party $seller = null,
        TransactionFlags $flags = new TransactionFlags,
    ): CanonicalDocument {
        $result = (new TotalsCalculator)->calculate($lines, $allowanceCharges, new CalculationPolicy(2, RoundingMode::HalfUp, VatStrategy::PerCategory));

        return new CanonicalDocument(
            id: '00000000-0000-7000-8000-'.str_pad((string) crc32($number), 12, '0', STR_PAD_LEFT),
            type: $type,
            kind: $kind,
            number: $number,
            uuid: '3cf5ee18-ee25-44ea-a444-'.substr(hash('sha256', $number), 0, 12),
            issueDate: '2026-10-21',
            issueTime: '13:24:00',
            currency: $currency,
            taxCurrency: 'SAR',
            seller: $seller ?? self::seller(),
            buyer: $buyer,
            lines: $result->lines,
            allowanceCharges: $result->allowanceCharges,
            taxSubtotals: $result->taxSubtotals,
            totals: $result->totals,
            environment: 'test',
            billingReferences: $references,
            supplyDate: $supplyDate,
            exchangeRate: $exchangeRate === null ? null : BigDecimal::of($exchangeRate),
            payment: $payment,
            flags: $flags,
        );
    }

    private static function line(
        string $name,
        string $quantity,
        string $price,
        string $category = 'S',
        string $rate = '15',
        ?string $discount = null,
        ?string $unitCode = null,
        ?string $exemptionCode = null,
        ?string $exemptionText = null,
    ): LineInput {
        return new LineInput(
            name: $name,
            quantity: BigDecimal::of($quantity),
            unitPrice: BigDecimal::of($price),
            vatCategory: $category,
            vatRate: BigDecimal::of($rate),
            discount: $discount === null ? null : BigDecimal::of($discount),
            unitCode: $unitCode,
            exemptionReasonCode: $exemptionCode,
            exemptionReasonText: $exemptionText,
        );
    }
}
