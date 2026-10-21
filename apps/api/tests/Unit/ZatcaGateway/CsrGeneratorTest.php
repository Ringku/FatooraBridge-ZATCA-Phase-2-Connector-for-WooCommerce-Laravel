<?php

namespace Tests\Unit\ZatcaGateway;

use App\Modules\ZatcaGateway\Onboarding\CsrGenerator;
use App\Modules\ZatcaGateway\Onboarding\CsrSubject;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\TestSigningKeys;
use Tests\TestCase;

class CsrGeneratorTest extends TestCase
{
    /** The CSR ZATCA SDK 3.0.8 generated (-csr -nonprod) and the ZATCA sandbox accepted on 2026-10-21. */
    private const SDK_CSR = 'tests/Fixtures/zatca-sdk/sandbox-accepted-csr-sdk-3.0.8.csr';

    #[Test]
    public function the_signed_part_matches_the_sdk_byte_for_byte(): void
    {
        $sdkCsr = (string) file_get_contents(base_path(self::SDK_CSR));
        $sdkPublicKey = openssl_pkey_get_details(openssl_csr_get_public_key($sdkCsr))['key'];

        $ours = (new CsrGenerator(new TestSigningKeys))->requestInfo($this->sdkSubject(), 'TSTZATCA-Code-Signing', $sdkPublicKey);

        $this->assertSame(bin2hex($this->firstElement($this->der($sdkCsr))), bin2hex($ours));
    }

    #[Test]
    public function the_csr_is_signed_by_the_egs_key_and_parses(): void
    {
        $keys = new TestSigningKeys;
        [$reference, $publicKeyPem] = $keys->generate('sandbox');

        $csr = (new CsrGenerator($keys))->generate($this->sdkSubject(), 'TSTZATCA-Code-Signing', $publicKeyPem, $reference, 'sandbox');

        $this->assertStringStartsWith('-----BEGIN CERTIFICATE REQUEST-----', $csr);
        $this->assertSame(
            ['C' => 'SA', 'OU' => '3999999999', 'O' => '3999999999', 'CN' => 'TST-886431145-399999999900003'],
            array_intersect_key(openssl_csr_get_subject($csr), array_flip(['C', 'OU', 'O', 'CN'])),
        );
        $this->assertSame($publicKeyPem, openssl_pkey_get_details(openssl_csr_get_public_key($csr))['key']);

        // Proof of possession: OpenSSL accepts the request and issues a certificate for the key.
        $certificate = TestSigningKeys::certificateForCsr($csr);
        $this->assertSame($publicKeyPem, openssl_pkey_get_details(openssl_pkey_get_public($certificate))['key']);
    }

    #[Test]
    public function inputs_follow_the_official_csr_rules(): void
    {
        $valid = $this->sdkSubject();
        $this->assertSame([], $valid->problems());
        $this->assertTrue($valid->issuesStandard() && $valid->issuesSimplified());

        $group = new CsrSubject('EGS-1', '1-A|2-B|3-C', '300000000010003', 'Riyadh Branch', 'Group Co', 'SA', '0100', 'RRRD2929', 'Retail');
        $this->assertArrayHasKey('organizationUnit', $group->problems(), 'VAT groups need the member TIN as OU');

        $bad = new CsrSubject('', 'ABC', '123', 'OU', 'O', 'Saudi', '1110', 'X', 'Y');
        $this->assertSame(['commonName', 'organizationIdentifier', 'serialNumber', 'countryCode', 'invoiceType'], array_keys($bad->problems()));

        $this->expectException(InvalidArgumentException::class);
        (new CsrGenerator(new TestSigningKeys))->requestInfo($bad, 'TSTZATCA-Code-Signing', 'x');
    }

    /** The inputs of docs/zatca-sources/sandbox-runs (csr.properties used with the SDK). */
    private function sdkSubject(): CsrSubject
    {
        return new CsrSubject(
            commonName: 'TST-886431145-399999999900003',
            serialNumber: '1-FatooraBridge|2-Test|3-6f1c2a9e-4b7d-4e2a-9c1b-2d8e7f3a5b60',
            organizationIdentifier: '399999999900003',
            organizationUnit: '3999999999',
            organizationName: '3999999999',
            countryCode: 'SA',
            invoiceType: '1100',
            location: 'RRRD2929',
            industry: 'Trading',
        );
    }

    private function der(string $pem): string
    {
        return base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem));
    }

    /** First element of the outer SEQUENCE (the CertificationRequestInfo), with its header. */
    private function firstElement(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7F : 0);
        $lengthByte = ord($der[$offset + 1]);
        if ($lengthByte < 0x80) {
            return substr($der, $offset, 2 + $lengthByte);
        }
        $count = $lengthByte & 0x7F;
        $length = (int) hexdec(bin2hex(substr($der, $offset + 2, $count)));

        return substr($der, $offset, 2 + $count + $length);
    }
}
