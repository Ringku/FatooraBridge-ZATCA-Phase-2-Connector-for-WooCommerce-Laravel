<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\HashService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Interoperability with the official ZATCA SDK 3.0.8, without needing the SDK installed.
 *
 * The fixture is our golden "simplified-basic" invoice signed by the SDK's own CLI with its
 * bundled sample certificate (`fatoora -sign`). Our hash, certificate handling and verifier
 * must agree with it exactly.
 */
class SdkSignatureInteropTest extends TestCase
{
    private string $sdkSigned;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sdkSigned = (string) file_get_contents(base_path('tests/Fixtures/zatca-sdk/simplified-signed-by-sdk-3.0.8.xml'));
    }

    #[Test]
    public function our_invoice_hash_equals_the_sdk_digest(): void
    {
        preg_match('#<ds:DigestValue>([^<]+)</ds:DigestValue>#', $this->sdkSigned, $sdkDigest);
        $unsigned = (string) file_get_contents(base_path('tests/Fixtures/golden/zatca-ubl-1.2/simplified-basic.xml'));

        $this->assertSame('zG/3OXy62W7Pr5oSRaxKKN7P8opobOp2qpjwHfoY4gs=', $sdkDigest[1]);
        $this->assertSame($sdkDigest[1], app(HashService::class)->hash($this->sdkSigned));
        $this->assertSame($sdkDigest[1], app(HashService::class)->hash($unsigned), 'Signing must not change the hashed content.');
    }

    #[Test]
    public function certificate_issuer_and_serial_are_written_like_the_sdk(): void
    {
        preg_match('#<ds:X509Certificate>([^<]+)</ds:X509Certificate>#', $this->sdkSigned, $certificate);
        $info = app(CertificateService::class)->parse($certificate[1]);

        $this->assertSame('CN=TSZEINVOICE-SubCA-1, DC=extgazt, DC=gov, DC=local', $info->issuerName);
        $this->assertSame('2475382876776561391517206651645660279462721580', $info->serialNumber);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $info->publicKeyPem);
        $this->assertSame('secp256k1', openssl_pkey_get_details(openssl_pkey_get_public($info->publicKeyPem))['ec']['curve_name']);
    }

    #[Test]
    public function our_verifier_accepts_the_sdk_signature(): void
    {
        $result = app(InvoiceSigner::class)->verify($this->sdkSigned);

        $this->assertSame(LayerStatus::Passed, $result->status, json_encode($result->toArray()));
    }

    #[Test]
    public function changing_a_signed_amount_is_detected(): void
    {
        $tampered = str_replace('<cbc:PayableAmount currencyID="SAR">104.65', '<cbc:PayableAmount currencyID="SAR">104.66', $this->sdkSigned);

        $result = app(InvoiceSigner::class)->verify($tampered);

        $this->assertSame(LayerStatus::Failed, $result->status);
        $this->assertSame(['INVOICE_HASH_MISMATCH', 'SIGNATURE_INVALID'], array_map(fn ($i) => $i->code, $result->issues));
    }

    #[Test]
    public function changing_the_signing_time_is_detected(): void
    {
        $tampered = preg_replace('#<xades:SigningTime>[^<]+#', '<xades:SigningTime>2020-01-01T00:00:00Z', $this->sdkSigned);

        $this->assertSame(['SIGNED_PROPERTIES_MISMATCH'], array_map(fn ($i) => $i->code, app(InvoiceSigner::class)->verify($tampered)->issues));
    }

    #[Test]
    public function unsigned_documents_are_reported(): void
    {
        $unsigned = (string) file_get_contents(base_path('tests/Fixtures/golden/zatca-ubl-1.2/simplified-basic.xml'));

        $this->assertSame('SIGNATURE_MISSING', app(InvoiceSigner::class)->verify($unsigned)->issues[0]->code);
    }
}
