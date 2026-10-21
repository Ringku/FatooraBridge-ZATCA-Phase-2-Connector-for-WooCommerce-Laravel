<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Security\SignedInvoice;
use App\Modules\ComplianceEngine\Contracts\Security\SigningCredential;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Qr\Tlv;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\CertificateSignature;
use App\Modules\ComplianceEngine\Security\HashService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CanonicalFixtures;
use Tests\Support\TestSigningKeys;
use Tests\TestCase;

class QrCodeTest extends TestCase
{
    private InvoiceSigner $signer;

    private string $certificatePem;

    protected function setUp(): void
    {
        parent::setUp();
        [$privatePem, $this->certificatePem] = TestSigningKeys::keyAndCertificate();
        $keys = new TestSigningKeys;
        $keys->add('k', $privatePem);
        $this->signer = new InvoiceSigner(new HashService, new CertificateService, $keys);
    }

    #[Test]
    public function tlv_round_trips_and_rejects_bad_input(): void
    {
        $fields = [2 => 'b', 1 => 'شركة', 9 => "\x00\xFF"];
        $encoded = Tlv::encode($fields);

        $this->assertSame("\x01\x08شركة\x02\x01b\x09\x02\x00\xFF", $encoded, 'ascending tags, byte lengths');
        $this->assertSame([1 => 'شركة', 2 => 'b', 9 => "\x00\xFF"], Tlv::decode($encoded));

        foreach ([fn () => Tlv::encode([1 => str_repeat('a', 256)]), fn () => Tlv::decode("\x01\x05ab")] as $bad) {
            try {
                $bad();
                $this->fail('Expected rejection');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function the_certificate_signature_is_extracted_exactly(): void
    {
        $info = app(CertificateService::class)->parse($this->certificatePem);
        $parts = CertificateSignature::split(base64_decode($info->base64));

        // Self-signed: the extracted signature must verify the extracted tbsCertificate.
        $this->assertSame(1, openssl_verify($parts['tbs'], $parts['signature'], $info->publicKeyPem, OPENSSL_ALGO_SHA256));
    }

    #[Test]
    public function tags_one_to_six_match_the_sdk_qr_byte_for_byte(): void
    {
        $sdkXml = (string) file_get_contents(base_path('tests/Fixtures/zatca-sdk/simplified-signed-by-sdk-3.0.8.xml'));
        preg_match("#<cbc:ID>QR</cbc:ID>\s*<cac:Attachment>\s*<cbc:EmbeddedDocumentBinaryObject[^>]*>([^<]+)#", $sdkXml, $sdkQr);
        preg_match('#<ds:SignatureValue>([^<]+)#', $sdkXml, $signatureValue);
        preg_match('#<ds:X509Certificate>([^<]+)#', $sdkXml, $certificate);
        $signed = new SignedInvoice($sdkXml, app(HashService::class)->hash($sdkXml), $signatureValue[1], app(CertificateService::class)->parse($certificate[1]));

        $ours = Tlv::decode(base64_decode(app(QrCodeService::class)->build(CanonicalFixtures::simplifiedBasic(), $signed)));
        $theirs = Tlv::decode(base64_decode($sdkQr[1]));

        foreach ([1, 2, 4, 5, 6] as $tag) {
            $this->assertSame($theirs[$tag], $ours[$tag], "tag {$tag}");
        }
        // Tag 3: SDK 3.0.8 appends "Z"; the ZATCA sandbox flags that, so we do not (Z-QR-03).
        $this->assertSame('2026-10-21T13:24:00Z', $theirs[3]);
        $this->assertSame('2026-10-21T13:24:00', $ours[3]);
        // Tags 7-9: SDK 3.0.8 does not follow the standard's table (register Z-QR-01).
        $this->assertSame($signatureValue[1], $ours[7]);
    }

    #[Test]
    public function simplified_and_standard_documents_get_the_right_tags_and_validate(): void
    {
        foreach ([CanonicalFixtures::simplifiedBasic(), CanonicalFixtures::standardB2bFull()] as $document) {
            [$xml, $qr] = $this->signWithQr($document);
            $tags = Tlv::decode(base64_decode($qr));

            $this->assertSame($document->kind->value === 'simplified' ? range(1, 9) : range(1, 8), array_keys($tags));
            $this->assertSame(LayerStatus::Passed, app(QrCodeService::class)->validate($xml)->status);
            $this->assertSame(LayerStatus::Passed, $this->signer->verify($xml)->status, 'the QR does not break the signature');
            $this->assertLessThanOrEqual(QrCodeService::MAX_LENGTH, strlen($qr));
            $this->assertSame([], app(QrCodeService::class)->validate($xml)->issues);
        }
    }

    #[Test]
    public function arabic_seller_names_are_measured_in_utf8_bytes(): void
    {
        [, $qr] = $this->signWithQr(CanonicalFixtures::arabicAndSpecialCharacters());
        $raw = base64_decode($qr);

        $this->assertSame(1, ord($raw[0]));
        $this->assertSame(strlen('شركة جسر الفاتورة للتجارة'), ord($raw[1]));
    }

    #[Test]
    public function the_qr_must_agree_with_the_invoice(): void
    {
        [$xml] = $this->signWithQr(CanonicalFixtures::simplifiedBasic());

        // Edit the total inside the QR only.
        preg_match('#<cbc:ID>QR</cbc:ID><cac:Attachment><cbc:EmbeddedDocumentBinaryObject mimeCode="text/plain">([^<]+)#', $xml, $m);
        $tags = Tlv::decode(base64_decode($m[1]));
        $tags[4] = '1.00';
        $forged = str_replace($m[1], base64_encode(Tlv::encode($tags)), $xml);
        $this->assertSame(['QR_TAG_MISMATCH:qr.tag4'], $this->codes($forged));

        // Edit the invoice after signing: the hash in the QR no longer matches.
        $this->assertContains('QR_TAG_MISMATCH:qr.tag6', $this->codes(str_replace('<cbc:ID>SIM-0001</cbc:ID>', '<cbc:ID>SIM-0002</cbc:ID>', $xml)));

        $this->assertSame(['QR_MALFORMED:'], $this->codes(str_replace($m[1], 'not base64!', $xml)));
        $this->assertSame(['QR_TOO_LONG:'], $this->codes(str_replace($m[1], str_repeat('A', 704), $xml)));
    }

    #[Test]
    public function a_document_gets_only_one_qr_code(): void
    {
        [$xml, $qr] = $this->signWithQr(CanonicalFixtures::simplifiedBasic());

        $this->expectException(InvalidArgumentException::class);
        app(QrCodeService::class)->embed($xml, $qr);
    }

    /** @return array{0: string, 1: string} [final XML, QR] */
    private function signWithQr(CanonicalDocument $document): array
    {
        $unsigned = app(XmlEngine::class)->generate($document, ChainContext::first())->xml;
        $signed = $this->signer->sign($unsigned, new SigningCredential('k', 'sandbox', $this->certificatePem), now());
        $qr = app(QrCodeService::class)->build($document, $signed);

        return [app(QrCodeService::class)->embed($signed->xml, $qr), $qr];
    }

    /** @return list<string> error codes only */
    private function codes(string $xml): array
    {
        $errors = array_filter(app(QrCodeService::class)->validate($xml)->issues, fn ($issue) => $issue->isError());

        return array_values(array_map(fn ($issue) => $issue->code.':'.$issue->field, $errors));
    }
}
