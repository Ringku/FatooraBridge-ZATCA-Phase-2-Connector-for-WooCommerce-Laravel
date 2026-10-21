<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Security\SignedInvoice;
use App\Modules\ComplianceEngine\Contracts\Security\SigningCredential;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\HashService;
use App\Modules\ComplianceEngine\Validation\SchemaValidator;
use Carbon\CarbonImmutable;
use DOMDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CanonicalFixtures;
use Tests\Support\TestSigningKeys;
use Tests\TestCase;

class InvoiceSignerTest extends TestCase
{
    private InvoiceSigner $signer;

    private string $certificatePem;

    private string $unsigned;

    protected function setUp(): void
    {
        parent::setUp();
        [$privatePem, $this->certificatePem] = TestSigningKeys::keyAndCertificate();
        $keys = new TestSigningKeys;
        $keys->add('key-1', $privatePem);
        $this->signer = new InvoiceSigner(new HashService, new CertificateService, $keys);
        $this->unsigned = app(XmlEngine::class)->generate(CanonicalFixtures::simplifiedBasic(), ChainContext::first())->xml;
    }

    #[Test]
    public function a_signed_invoice_verifies_and_keeps_the_unsigned_hash(): void
    {
        $signed = $this->sign();

        $this->assertSame(app(HashService::class)->hash($this->unsigned), $signed->invoiceHash);
        $this->assertSame($signed->invoiceHash, app(HashService::class)->hash($signed->xml));
        $this->assertSame(LayerStatus::Passed, $this->signer->verify($signed->xml)->status);
        $this->assertSame(1, openssl_verify(base64_decode($signed->invoiceHash), base64_decode($signed->signatureValue), app(CertificateService::class)->parse($this->certificatePem)->publicKeyPem, OPENSSL_ALGO_SHA256));
    }

    #[Test]
    public function removing_the_stamp_gives_back_the_unsigned_document(): void
    {
        $xml = $this->sign()->xml;
        $stripped = preg_replace(['#<ext:UBLExtensions[^>]*>.*?</ext:UBLExtensions>#s', '#<cac:Signature>.*?</cac:Signature>#s'], '', $xml);

        $this->assertSame($this->unsigned, $stripped);
    }

    #[Test]
    public function the_stamp_has_the_structure_of_the_standard_and_the_sdk(): void
    {
        $dom = new DOMDocument;
        $dom->loadXML($this->sign(CarbonImmutable::parse('2026-10-21 10:00:00', 'Asia/Riyadh'))->xml);
        $x = new \DOMXPath($dom);
        $x->registerNamespace('inv', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $x->registerNamespace('ext', 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2');
        $x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $x->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
        $x->registerNamespace('xades', 'http://uri.etsi.org/01903/v1.3.2#');

        $this->assertSame('UBLExtensions', $dom->documentElement->firstChild->localName, 'stamp is the first child');
        $this->assertSame('urn:oasis:names:specification:ubl:dsig:enveloped:xades', $x->evaluate('string(//ext:ExtensionURI)'));                // BR-KSA-30
        $this->assertSame('urn:oasis:names:specification:ubl:signature:1', $x->evaluate('string(//ext:UBLExtension//cbc:ID)'));               // BR-KSA-28
        $this->assertSame('urn:oasis:names:specification:ubl:signature:Invoice', $x->evaluate('string(/inv:Invoice/cac:Signature/cbc:ID)')); // BR-KSA-29
        $this->assertSame('AccountingSupplierParty', $x->query('/inv:Invoice/cac:Signature')->item(0)->nextSibling->localName);
        $this->assertSame(4.0, $x->evaluate('count(//ds:Reference[@URI=""]/ds:Transforms/ds:Transform)'));
        $this->assertSame('http://www.w3.org/2001/04/xmldsig-more#ecdsa-sha256', $x->evaluate('string(//ds:SignatureMethod/@Algorithm)'));
        $this->assertSame('2026-10-21T07:00:00Z', $x->evaluate('string(//xades:SigningTime)'), 'signing time in UTC');
    }

    #[Test]
    public function the_signed_document_is_still_valid_ubl(): void
    {
        if (! is_file((string) config('fatoora.validation.ubl_xsd'))) {
            $this->markTestSkipped('UBL 2.1 XSD not configured (FATOORA_UBL_XSD).');
        }

        $this->assertSame(LayerStatus::Passed, app(SchemaValidator::class)->validate($this->sign()->xml)->status);
    }

    #[Test]
    public function a_document_cannot_be_signed_twice(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->signer->sign($this->sign()->xml, new SigningCredential('key-1', 'sandbox', $this->certificatePem), CarbonImmutable::now());
    }

    private function sign(?CarbonImmutable $at = null): SignedInvoice
    {
        return $this->signer->sign($this->unsigned, new SigningCredential('key-1', 'sandbox', $this->certificatePem), $at ?? CarbonImmutable::now());
    }
}
