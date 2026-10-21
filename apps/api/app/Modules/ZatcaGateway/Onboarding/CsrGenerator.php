<?php

namespace App\Modules\ZatcaGateway\Onboarding;

use App\Modules\ComplianceEngine\Contracts\Security\KeyOperator;
use InvalidArgumentException;
use RuntimeException;

/**
 * PKCS#10 certificate signing request for an EGS unit, signed with the unit's key through
 * the KeyOperator (the private key never leaves the vault boundary).
 *
 * Layout: the CertificationRequestInfo is byte-for-byte what ZATCA SDK 3.0.8 produces for the
 * same inputs (CsrGeneratorTest), and such a CSR was accepted by the ZATCA sandbox on
 * 2026-10-21. Subject C, OU, O, CN; extension request with the certificate template name
 * (1.3.6.1.4.1.311.20.2) and a directoryName subjectAltName holding SN (serial number),
 * UID (VAT number), title (invoice type), registeredAddress (location) and businessCategory
 * (industry). Register item Z-CSR-02.
 */
final class CsrGenerator
{
    private const OID_EXTENSION_REQUEST = '1.2.840.113549.1.9.14';

    private const OID_CERTIFICATE_TEMPLATE_NAME = '1.3.6.1.4.1.311.20.2';

    private const OID_SUBJECT_ALT_NAME = '2.5.29.17';

    private const OID_ECDSA_WITH_SHA256 = '1.2.840.10045.4.3.2';

    public function __construct(private readonly KeyOperator $keys) {}

    /** Signed CSR as PEM. */
    public function generate(CsrSubject $subject, string $templateName, string $publicKeyPem, string $keyReference, string $environment): string
    {
        $info = $this->requestInfo($subject, $templateName, $publicKeyPem);
        $signature = $this->keys->sign($keyReference, $environment, $info);

        $der = Der::sequence($info, Der::sequence(Der::oid(self::OID_ECDSA_WITH_SHA256)), Der::bitString($signature));

        return "-----BEGIN CERTIFICATE REQUEST-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE REQUEST-----\n";
    }

    /** DER CertificationRequestInfo (the signed part). */
    public function requestInfo(CsrSubject $subject, string $templateName, string $publicKeyPem): string
    {
        if (($problems = $subject->problems()) !== []) {
            throw new InvalidArgumentException('Invalid CSR input: '.implode(' ', $problems));
        }

        $name = Der::sequence(
            $this->rdn('2.5.4.6', Der::printable($subject->countryCode)),
            $this->rdn('2.5.4.11', Der::utf8($subject->organizationUnit)),
            $this->rdn('2.5.4.10', Der::utf8($subject->organizationName)),
            $this->rdn('2.5.4.3', Der::utf8($subject->commonName)),
        );

        $alternativeName = Der::sequence(Der::context(4, Der::sequence(
            $this->rdn('2.5.4.4', Der::utf8($subject->serialNumber)),
            $this->rdn('0.9.2342.19200300.100.1.1', Der::utf8($subject->organizationIdentifier)),
            $this->rdn('2.5.4.12', Der::utf8($subject->invoiceType)),
            $this->rdn('2.5.4.26', Der::utf8($subject->location)),
            $this->rdn('2.5.4.15', Der::utf8($subject->industry)),
        )));

        $extensions = Der::sequence(
            Der::sequence(Der::oid(self::OID_CERTIFICATE_TEMPLATE_NAME), Der::octetString(Der::utf8($templateName))),
            Der::sequence(Der::oid(self::OID_SUBJECT_ALT_NAME), Der::octetString($alternativeName)),
        );

        return Der::sequence(
            Der::integer(0),
            $name,
            $this->publicKeyInfo($publicKeyPem),
            Der::context(0, Der::sequence(Der::oid(self::OID_EXTENSION_REQUEST), Der::set($extensions))),
        );
    }

    private function rdn(string $oid, string $value): string
    {
        return Der::set(Der::sequence(Der::oid($oid), $value));
    }

    /** SubjectPublicKeyInfo exactly as OpenSSL encodes it (named curve). */
    private function publicKeyInfo(string $publicKeyPem): string
    {
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $publicKeyPem), true);
        if ($der === false || $der === '' || $der[0] !== "\x30") {
            throw new RuntimeException('The public key is not a PEM SubjectPublicKeyInfo.');
        }

        return $der;
    }
}
