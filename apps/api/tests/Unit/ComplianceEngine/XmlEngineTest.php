<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Xml\UblSerializer;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CanonicalFixtures;
use Tests\TestCase;

/**
 * Structural and arithmetic invariants of the generated XML, checked by parsing the output
 * (rule ids from the ZATCA XML Implementation Standard v1.2).
 */
class XmlEngineTest extends TestCase
{
    /** @return iterable<string, array{CanonicalDocument}> */
    public static function documents(): iterable
    {
        foreach (CanonicalFixtures::all() as $name => $document) {
            yield $name => [$document];
        }
    }

    #[Test]
    #[DataProvider('documents')]
    public function totals_in_the_xml_are_internally_consistent(CanonicalDocument $document): void
    {
        $x = $this->xpath($document);
        $sum = fn (string $query) => array_reduce(iterator_to_array($x->query($query)), fn (BigDecimal $carry, $node) => $carry->plus($node->textContent), BigDecimal::zero());
        $value = fn (string $query) => BigDecimal::of($x->evaluate("string({$query})"));
        $total = '/inv:Invoice/cac:LegalMonetaryTotal';
        $breakdown = '/inv:Invoice/cac:TaxTotal[cac:TaxSubtotal]';

        // BR-CO-10 / §9.2: sum of line net amounts
        $this->assertTrue($sum('/inv:Invoice/cac:InvoiceLine/cbc:LineExtensionAmount')->isEqualTo($value("{$total}/cbc:LineExtensionAmount")));
        // BR-CO-13: tax exclusive = lines - allowances + charges
        $this->assertTrue($value("{$total}/cbc:LineExtensionAmount")
            ->minus($sum("/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='false']/cbc:Amount"))
            ->plus($sum("/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='true']/cbc:Amount"))
            ->isEqualTo($value("{$total}/cbc:TaxExclusiveAmount")));
        // §8.5: total VAT is the sum of the category amounts
        $this->assertTrue($sum("{$breakdown}/cac:TaxSubtotal/cbc:TaxAmount")->isEqualTo($value("{$breakdown}/cbc:TaxAmount")));
        // BR-CO-15: tax inclusive = tax exclusive + VAT
        $this->assertTrue($value("{$total}/cbc:TaxExclusiveAmount")->plus($value("{$breakdown}/cbc:TaxAmount"))->isEqualTo($value("{$total}/cbc:TaxInclusiveAmount")));
        // §9.6 / §10: category VAT = taxable x rate, rounded half-up on document level
        foreach ($x->query("{$breakdown}/cac:TaxSubtotal") as $subtotal) {
            $expected = BigDecimal::of($x->evaluate('string(cbc:TaxableAmount)', $subtotal))
                ->multipliedBy($x->evaluate('string(cac:TaxCategory/cbc:Percent)', $subtotal) ?: '0')
                ->dividedBy(100, 10, RoundingMode::HalfUp)
                ->toScale(2, RoundingMode::HalfUp);
            $this->assertTrue($expected->isEqualTo($x->evaluate('string(cbc:TaxAmount)', $subtotal)));
        }
        // BR-KSA-50: line amount with VAT = line net + line VAT
        foreach ($x->query('/inv:Invoice/cac:InvoiceLine') as $line) {
            $this->assertTrue(BigDecimal::of($x->evaluate('string(cbc:LineExtensionAmount)', $line))
                ->plus($x->evaluate('string(cac:TaxTotal/cbc:TaxAmount)', $line))
                ->isEqualTo($x->evaluate('string(cac:TaxTotal/cbc:RoundingAmount)', $line)));
        }
    }

    #[Test]
    #[DataProvider('documents')]
    public function required_header_elements_are_present(CanonicalDocument $document): void
    {
        $x = $this->xpath($document);

        $this->assertSame('reporting:1.0', $x->evaluate('string(/inv:Invoice/cbc:ProfileID)'));       // BR-KSA-EN16931-01
        $this->assertSame('SAR', $x->evaluate('string(/inv:Invoice/cbc:TaxCurrencyCode)'));           // BR-KSA-68
        $this->assertMatchesRegularExpression('/^0[12][01]{5}$/', $x->evaluate('string(/inv:Invoice/cbc:InvoiceTypeCode/@name)')); // BR-KSA-06
        $this->assertSame('7', $x->evaluate("string(/inv:Invoice/cac:AdditionalDocumentReference[cbc:ID='ICV']/cbc:UUID)"));
        $this->assertSame(1.0, $x->evaluate('count(/inv:Invoice/cac:TaxTotal[cac:TaxSubtotal])'));      // BR-KSA-EN16931-08
        $this->assertSame(1.0, $x->evaluate('count(/inv:Invoice/cac:TaxTotal[not(cac:TaxSubtotal)])')); // BR-KSA-EN16931-09
        $this->assertSame('SAR', $x->evaluate('string(/inv:Invoice/cac:TaxTotal[not(cac:TaxSubtotal)]/cbc:TaxAmount/@currencyID)'));
    }

    #[Test]
    #[DataProvider('documents')]
    public function there_are_no_empty_elements_except_the_schema_required_customer_party(CanonicalDocument $document): void
    {
        $empty = [];
        foreach ($this->xpath($document)->query('//*[not(*) and not(normalize-space())]') as $node) {
            $empty[] = $node->nodeName;
        }

        // BR-KSA-F-03. An empty AccountingCustomerParty for simplified documents without a buyer
        // is open in the verification register (Z-XML-07) until checked with the official SDK.
        $this->assertSame($document->buyer === null ? ['cac:AccountingCustomerParty'] : [], $empty);
    }

    #[Test]
    public function document_type_and_subtype_codes_follow_the_standard(): void
    {
        $codes = [];
        foreach (CanonicalFixtures::all() as $name => $document) {
            $x = $this->xpath($document);
            $codes[$name] = $x->evaluate('string(/inv:Invoice/cbc:InvoiceTypeCode)').'/'.$x->evaluate('string(/inv:Invoice/cbc:InvoiceTypeCode/@name)');
        }

        $this->assertSame('388/0200000', $codes['simplified-basic']);
        $this->assertSame('388/0100000', $codes['standard-b2b-full']);
        $this->assertSame('381/0200000', $codes['credit-note-simplified']);
        $this->assertSame('383/0100000', $codes['debit-note-standard']);
        $this->assertSame('388/0200010', $codes['arabic-and-special-characters']); // summary flag, position 6
    }

    #[Test]
    public function foreign_currency_documents_report_vat_in_sar(): void
    {
        $x = $this->xpath(CanonicalFixtures::foreignCurrency());

        $this->assertSame('149.99', $x->evaluate("string(/inv:Invoice/cac:TaxTotal[cac:TaxSubtotal]/cbc:TaxAmount[@currencyID='USD'])"));
        $this->assertSame('562.46', $x->evaluate("string(/inv:Invoice/cac:TaxTotal[not(cac:TaxSubtotal)]/cbc:TaxAmount[@currencyID='SAR'])")); // 149.99 x 3.75
    }

    #[Test]
    public function credit_notes_carry_the_billing_reference_and_reason(): void
    {
        $x = $this->xpath(CanonicalFixtures::creditNote());

        $this->assertSame('SIM-0001', $x->evaluate('string(/inv:Invoice/cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID)')); // BR-KSA-56
        $this->assertSame('Returned goods', $x->evaluate('string(/inv:Invoice/cac:PaymentMeans/cbc:InstructionNote)'));                // KSA-10
    }

    #[Test]
    public function special_characters_and_arabic_survive_a_round_trip(): void
    {
        $x = $this->xpath(CanonicalFixtures::arabicAndSpecialCharacters());

        $this->assertSame('قهوة عربية & هيل <500g>', $x->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cac:Item/cbc:Name)'));
        $this->assertSame('شركة جسر الفاتورة للتجارة', $x->evaluate('string(//cac:AccountingSupplierParty//cbc:RegistrationName)'));
    }

    #[Test]
    public function generation_is_deterministic(): void
    {
        $engine = app(XmlEngine::class);
        $document = CanonicalFixtures::standardB2bFull();

        $this->assertSame(
            $engine->generate($document, ChainContext::first())->xml,
            $engine->generate($document, ChainContext::first())->xml,
        );
    }

    #[Test]
    public function the_first_previous_invoice_hash_is_the_encoded_sha256_of_zero(): void
    {
        // BR-KSA-26: base64 of the SHA-256 (hex) of the character "0"
        $this->assertSame(base64_encode(hash('sha256', '0')), ChainContext::FIRST_PREVIOUS_INVOICE_HASH);
        $this->assertSame(1, ChainContext::first()->invoiceCounter);
    }

    #[Test]
    public function file_names_follow_section_14(): void
    {
        $generated = app(XmlEngine::class)->generate(CanonicalFixtures::standardB2bFull(), ChainContext::first());

        $this->assertSame('399999999900003_20261021T132400_INV-2026-0001.xml', $generated->fileName);
        $this->assertSame('zatca-ubl-1.2', $generated->mapperKey);
        $this->assertSame(hash('sha256', $generated->xml), $generated->sha256());
    }

    #[Test]
    public function unknown_mappers_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(XmlEngine::class)->generate(CanonicalFixtures::simplifiedBasic(), ChainContext::first(), 'zatca-ubl-9.9');
    }

    private function xpath(CanonicalDocument $document): DOMXPath
    {
        $dom = new DOMDocument;
        $this->assertTrue($dom->loadXML(app(XmlEngine::class)->generate($document, new ChainContext(7, ChainContext::FIRST_PREVIOUS_INVOICE_HASH))->xml, LIBXML_NONET));

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('inv', UblSerializer::NS_INVOICE);
        $xpath->registerNamespace('cac', UblSerializer::NS_CAC);
        $xpath->registerNamespace('cbc', UblSerializer::NS_CBC);

        return $xpath;
    }
}
