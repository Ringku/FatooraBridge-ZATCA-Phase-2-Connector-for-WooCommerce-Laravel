<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Canonical\Address;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\Party;
use App\Modules\ComplianceEngine\Contracts\Canonical\TransactionFlags;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Validation\BusinessRules\BuyerRules;
use App\Modules\ComplianceEngine\Validation\BusinessRules\DocumentRules;
use App\Modules\ComplianceEngine\Validation\BusinessRules\SellerRules;
use App\Modules\ComplianceEngine\Validation\BusinessRules\VatRules;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\CanonicalFixtures;

class BusinessRulesTest extends TestCase
{
    #[Test]
    public function complete_fixtures_have_no_errors(): void
    {
        foreach (['simplifiedBasic', 'debitNote', 'foreignCurrency', 'creditNote'] as $fixture) {
            $this->assertSame([], $this->errorCodes(CanonicalFixtures::$fixture()), $fixture);
        }
    }

    #[Test]
    public function seller_vat_number_identification_and_address_are_required(): void
    {
        $document = $this->with(CanonicalFixtures::simplifiedBasic(), seller: new Party('Seller', vatNumber: '123', commercialRegistration: 'CR-1', address: new Address('Street', '12', null, null, 'Riyadh', '1234', 'SA')));

        $this->assertEqualsCanonicalizing(
            ['SELLER_VAT_NUMBER_INVALID', 'SELLER_IDENTIFICATION_INVALID', 'SELLER_ADDRESS_INCOMPLETE', 'SELLER_BUILDING_NUMBER_INVALID', 'SELLER_POSTAL_CODE_INVALID'],
            array_unique($this->errorCodes($document)),
        );
        $this->assertContains('seller.address.district', $this->fields($document));
    }

    #[Test]
    public function standard_documents_need_buyer_identification_and_address(): void
    {
        $document = $this->with(CanonicalFixtures::foreignCurrency(), buyer: new Party('Buyer', address: new Address(city: 'Riyadh', countryCode: 'SA', postalCode: '1')));

        $codes = $this->errorCodes($document);
        $this->assertContains('BUYER_IDENTIFICATION_REQUIRED', $codes);
        $this->assertContains('BUYER_ADDRESS_INCOMPLETE', $codes);
        $this->assertContains('BUYER_POSTAL_CODE_INVALID', $codes);
        $this->assertContains('customer.address.country_subentity', $this->fields($document));
        $this->assertContains('customer.address.building_number', $this->fields($document));
    }

    #[Test]
    public function buyer_other_id_needs_an_accepted_scheme(): void
    {
        $buyer = CanonicalFixtures::businessBuyer();
        $document = $this->with(CanonicalFixtures::debitNote(), buyer: new Party($buyer->name, otherId: 'A 1', otherIdScheme: 'XYZ', address: $buyer->address));

        $this->assertContains('BUYER_ID_SCHEME_INVALID', $this->errorCodes($document));
        $this->assertContains('BUYER_ID_INVALID', $this->errorCodes($document));
    }

    #[Test]
    public function simplified_documents_do_not_need_buyer_details(): void
    {
        $this->assertSame([], $this->errorCodes($this->with(CanonicalFixtures::simplifiedBasic(), buyer: null)));
    }

    #[Test]
    public function standard_tax_invoices_need_a_supply_date_but_notes_do_not(): void
    {
        $this->assertContains('SUPPLY_DATE_REQUIRED', $this->errorCodes($this->with(CanonicalFixtures::foreignCurrency(), supplyDate: null)));
        $this->assertNotContains('SUPPLY_DATE_REQUIRED', $this->errorCodes($this->with(CanonicalFixtures::debitNote(), supplyDate: null)));
    }

    #[Test]
    public function issue_dates_in_the_future_are_rejected(): void
    {
        $this->assertContains('ISSUE_DATE_IN_FUTURE', $this->errorCodes($this->with(CanonicalFixtures::simplifiedBasic(), issueDate: '2999-01-01')));
    }

    #[Test]
    public function transaction_flags_follow_ksa_rules(): void
    {
        $this->assertContains('SIMPLIFIED_FLAG_NOT_ALLOWED', $this->errorCodes($this->with(CanonicalFixtures::simplifiedBasic(), flags: new TransactionFlags(export: true))));
        $this->assertContains('SELF_BILLED_EXPORT_NOT_ALLOWED', $this->errorCodes($this->with(CanonicalFixtures::foreignCurrency(), flags: new TransactionFlags(export: true, selfBilled: true))));
    }

    #[Test]
    public function payment_means_codes_are_limited(): void
    {
        $this->assertContains('PAYMENT_MEANS_CODE_INVALID', $this->errorCodes($this->with(CanonicalFixtures::simplifiedBasic(), payment: ['means_code' => '97'])));
    }

    #[Test]
    public function notes_need_reference_reason_and_payment_means(): void
    {
        $codes = $this->errorCodes($this->with(CanonicalFixtures::creditNote(), billingReferences: [], payment: null));

        $this->assertContains('BILLING_REFERENCE_REQUIRED', $codes);
        $this->assertContains('NOTE_REASON_REQUIRED', $codes);
        $this->assertContains('PAYMENT_MEANS_REQUIRED', $codes);
    }

    #[Test]
    public function category_o_cannot_be_mixed_and_sdk_conflicts_are_warnings(): void
    {
        $mixed = CanonicalFixtures::mixedVatCategories();
        $this->assertSame([], $this->errorCodes($mixed));
        $this->assertContains('SDK_STANDARD_WITH_EXEMPTIONS', $this->warningCodes($mixed));

        $this->assertContains('SDK_MULTIPLE_ALLOWANCE_CHARGES', $this->warningCodes(CanonicalFixtures::standardB2bFull()));
        $this->assertContains('SDK_LINE_VAT_NOT_EXACT', $this->warningCodes(CanonicalFixtures::creditNote())); // 45.50 x 15% = 6.825
        $this->assertNotContains('SDK_LINE_VAT_NOT_EXACT', $this->warningCodes(CanonicalFixtures::simplifiedBasic())); // 91.00 x 15% = 13.65
    }

    /** @return list<ValidationIssue> */
    private function issues(CanonicalDocument $document): array
    {
        $rules = [new SellerRules, new BuyerRules, new DocumentRules, new VatRules];

        return array_merge(...array_map(fn ($rule) => $rule->check($document), $rules));
    }

    /** @return list<string> */
    private function errorCodes(CanonicalDocument $document): array
    {
        return array_values(array_map(fn (ValidationIssue $i) => $i->code, array_filter($this->issues($document), fn (ValidationIssue $i) => $i->isError())));
    }

    /** @return list<string> */
    private function warningCodes(CanonicalDocument $document): array
    {
        return array_values(array_map(fn (ValidationIssue $i) => $i->code, array_filter($this->issues($document), fn (ValidationIssue $i) => ! $i->isError())));
    }

    /** @return list<string|null> */
    private function fields(CanonicalDocument $document): array
    {
        return array_map(fn (ValidationIssue $i) => $i->field, $this->issues($document));
    }

    /** Copy of a fixture with some properties replaced. */
    private function with(CanonicalDocument $document, mixed ...$changes): CanonicalDocument
    {
        $values = get_object_vars($document);
        foreach ($changes as $key => $value) {
            $values[$key] = $value;
        }

        return new CanonicalDocument(...$values);
    }
}
