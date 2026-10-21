<?php

namespace Tests\Feature\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Xml\UblSerializer;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\CanonicalDocumentFactory;
use App\Modules\Tenancy\Contracts\TenantContext;
use Database\Seeders\TaxCategorySeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

/**
 * End to end: API input -> stored document -> canonical document -> XML.
 */
class StoredDocumentXmlTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    #[Test]
    public function xml_for_a_stored_invoice_reflects_exactly_what_was_stored(): void
    {
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);
        ['organization' => $org] = $this->registerAccount();
        $org->forceFill(['vat_number' => '399999999900003', 'commercial_registration' => '1010010000'])->save();

        $id = $this->withToken($this->issueApiKey($org, ['invoices:write']))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV/77', 'kind' => 'standard', 'issue_date' => '2026-10-21', 'issue_time' => '08:15:30',
                'supply_date' => '2026-10-21', 'currency' => 'SAR', 'payment' => ['means_code' => '10'],
                'customer' => ['name' => 'Buyer Co', 'vat_number' => '300000000000003', 'address' => [
                    'street' => 'Olaya St', 'building_number' => '1111', 'district' => 'Olaya', 'city' => 'Riyadh', 'postal_code' => '12345', 'country_code' => 'SA',
                ]],
                'lines' => [
                    ['name' => 'Widget', 'quantity' => '3', 'unit_price' => '19.99', 'discount' => '1.00', 'vat_category' => 'S', 'vat_rate' => '15'],
                    ['name' => 'Export', 'quantity' => '1', 'unit_price' => '50', 'vat_category' => 'Z', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-32'],
                ],
                'allowance_charges' => [['type' => 'charge', 'amount' => '5.00', 'vat_category' => 'S', 'vat_rate' => '15', 'reason' => 'Freight', 'reason_code' => 'FC']],
            ])->assertStatus(202)->json('data.id');

        $generated = app(TenantContext::class)->run($org->id, fn () => app(XmlEngine::class)->generate(
            app(CanonicalDocumentFactory::class)->fromModel(Document::findOrFail($id)),
            new ChainContext(42, 'cHJldmlvdXM='),
        ));

        $dom = new DOMDocument;
        $dom->loadXML($generated->xml, LIBXML_NONET);
        $x = new DOMXPath($dom);
        $x->registerNamespace('inv', UblSerializer::NS_INVOICE);
        $x->registerNamespace('cac', UblSerializer::NS_CAC);
        $x->registerNamespace('cbc', UblSerializer::NS_CBC);

        $this->assertSame('INV/77', $x->evaluate('string(/inv:Invoice/cbc:ID)'));
        $this->assertSame('08:15:30', $x->evaluate('string(/inv:Invoice/cbc:IssueTime)'));
        $this->assertSame('1010010000', $x->evaluate("string(//cac:AccountingSupplierParty//cbc:ID[@schemeID='CRN'])"));
        $this->assertSame('300000000000003', $x->evaluate('string(//cac:AccountingCustomerParty//cbc:CompanyID)'));
        $this->assertSame('42', $x->evaluate("string(/inv:Invoice/cac:AdditionalDocumentReference[cbc:ID='ICV']/cbc:UUID)"));
        $this->assertSame('cHJldmlvdXM=', $x->evaluate("string(/inv:Invoice/cac:AdditionalDocumentReference[cbc:ID='PIH']//cbc:EmbeddedDocumentBinaryObject)"));
        $this->assertSame('3', $x->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cbc:InvoicedQuantity)'));
        $this->assertSame('58.97', $x->evaluate('string(/inv:Invoice/cac:InvoiceLine[1]/cbc:LineExtensionAmount)'));
        $this->assertSame('Export of goods', $x->evaluate("string(//cac:TaxSubtotal[cac:TaxCategory/cbc:ID='Z']//cbc:TaxExemptionReason)"));
        $this->assertSame('9.60', $x->evaluate('string(/inv:Invoice/cac:TaxTotal[cac:TaxSubtotal]/cbc:TaxAmount)')); // (58.97 + 5.00) x 15%
        $this->assertSame('123.57', $x->evaluate('string(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        $this->assertSame('399999999900003_20261021T081530_INV-77.xml', $generated->fileName);
    }
}
