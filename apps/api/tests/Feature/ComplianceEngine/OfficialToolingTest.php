<?php

namespace Tests\Feature\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Security\SigningCredential;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Validation\SdkValidator;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationPipeline;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\HashService;
use App\Modules\ComplianceEngine\Validation\SchemaValidator;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CanonicalFixtures;
use Tests\Support\TestSigningKeys;
use Tests\TestCase;

/**
 * Runs the real UBL 2.1 XSD and the official ZATCA SDK when they are installed locally
 * (FATOORA_UBL_XSD / FATOORA_SDK_HOME). Skipped — never silently passed — otherwise.
 */
class OfficialToolingTest extends TestCase
{
    #[Test]
    public function every_golden_document_is_valid_against_the_ubl_xsd(): void
    {
        $this->requireXsd();

        foreach (CanonicalFixtures::all() as $name => $document) {
            $result = app(SchemaValidator::class)->validate(app(XmlEngine::class)->generate($document, ChainContext::first())->xml);
            $this->assertSame(LayerStatus::Passed, $result->status, $name.': '.json_encode($result->toArray()));
        }
    }

    #[Test]
    public function xml_with_elements_out_of_order_fails_the_xsd(): void
    {
        $this->requireXsd();
        $xml = app(XmlEngine::class)->generate(CanonicalFixtures::simplifiedBasic(), ChainContext::first())->xml;
        $broken = preg_replace('#(\s*<cbc:ProfileID>.*?</cbc:ProfileID>)(\s*<cbc:ID>.*?</cbc:ID>)#s', '$2$1', $xml);

        $result = app(SchemaValidator::class)->validate($broken);

        $this->assertSame(LayerStatus::Failed, $result->status);
        $this->assertSame('XSD_INVALID', $result->issues[0]->code);
    }

    #[Test]
    public function missing_xsd_is_reported_as_unavailable(): void
    {
        $result = (new SchemaValidator(null))->validate('<Invoice/>');

        $this->assertSame(LayerStatus::Unavailable, $result->status);
    }

    #[Test]
    public function the_official_sdk_passes_standard_documents_that_follow_its_rules(): void
    {
        $this->requireSdk();

        foreach (['debitNote', 'foreignCurrency'] as $fixture) {
            $xml = app(XmlEngine::class)->generate(CanonicalFixtures::$fixture(), ChainContext::first())->xml;
            $result = app(SdkValidator::class)->validate($xml, signed: false);
            $this->assertSame(LayerStatus::Passed, $result->status, $fixture.': '.json_encode($result->toArray()));
            $this->assertSame('3.0.8', $result->validatorVersion);
        }
    }

    #[Test]
    public function unsigned_simplified_documents_only_miss_the_signing_rules(): void
    {
        $this->requireSdk();

        $report = app(ValidationPipeline::class)->validate(CanonicalFixtures::simplifiedBasic(), withSdk: true);
        $sdk = $report->layer(ValidationLayer::ZatcaSdk);

        $this->assertSame(LayerStatus::Passed, $sdk->status, json_encode($sdk->toArray()));
        $this->assertStringContainsString('BR-KSA-60', (string) $sdk->note);
        $this->assertSame(LayerStatus::Passed, $report->localStatus());
    }

    #[Test]
    public function sdk_findings_are_reported_separately_from_local_validation(): void
    {
        $this->requireSdk();

        // 45.50 x 15% = 6.825: valid per the standard, reported by SDK 3.0.8 (register Z-SDK-02).
        $report = app(ValidationPipeline::class)->validate(CanonicalFixtures::creditNote(), withSdk: true);

        $this->assertSame(LayerStatus::Passed, $report->localStatus());
        $this->assertSame(LayerStatus::Failed, $report->sdkStatus());
        $this->assertSame(['BR-KSA-50'], array_map(fn ($i) => $i->code, $report->layer(ValidationLayer::ZatcaSdk)->issues));
    }

    #[Test]
    public function our_invoice_hash_equals_the_sdk_hash_for_unsigned_and_signed_documents(): void
    {
        $this->requireSdk();
        [$privatePem, $certificatePem] = TestSigningKeys::keyAndCertificate();
        $keys = new TestSigningKeys;
        $keys->add('k', $privatePem);
        $signer = new InvoiceSigner(new HashService, new CertificateService, $keys);

        foreach (['standardB2bFull', 'arabicAndSpecialCharacters'] as $fixture) {
            $unsigned = app(XmlEngine::class)->generate(CanonicalFixtures::$fixture(), new ChainContext(3, 'cHJldmlvdXM='))->xml;
            $signed = $signer->sign($unsigned, new SigningCredential('k', 'sandbox', $certificatePem), now());

            $this->assertSame(app(SdkValidator::class)->hash($unsigned), app(HashService::class)->hash($unsigned), $fixture);
            $this->assertSame(app(SdkValidator::class)->hash($signed->xml), $signed->invoiceHash, $fixture.' (signed)');
        }
    }

    #[Test]
    public function a_standard_document_signed_with_qr_passes_every_sdk_check(): void
    {
        $this->requireSdk();
        [$privatePem, $certificatePem] = TestSigningKeys::keyAndCertificate();
        $keys = new TestSigningKeys;
        $keys->add('k', $privatePem);
        $signer = new InvoiceSigner(new HashService, new CertificateService, $keys);
        $document = CanonicalFixtures::debitNote();

        $signed = $signer->sign(app(XmlEngine::class)->generate($document, ChainContext::first())->xml, new SigningCredential('k', 'sandbox', $certificatePem), now());
        $final = app(QrCodeService::class)->embed($signed->xml, app(QrCodeService::class)->build($document, $signed));
        $result = app(SdkValidator::class)->validate($final, signed: true);

        $this->assertSame(LayerStatus::Passed, $result->status, json_encode($result->toArray()));
    }

    private function requireXsd(): void
    {
        if (! is_file((string) config('fatoora.validation.ubl_xsd'))) {
            $this->markTestSkipped('UBL 2.1 XSD not configured (FATOORA_UBL_XSD).');
        }
    }

    private function requireSdk(): void
    {
        if (! is_file(config('fatoora.validation.sdk.home').'/Apps/global.json')) {
            $this->markTestSkipped('ZATCA SDK not configured (FATOORA_SDK_HOME).');
        }
    }
}
