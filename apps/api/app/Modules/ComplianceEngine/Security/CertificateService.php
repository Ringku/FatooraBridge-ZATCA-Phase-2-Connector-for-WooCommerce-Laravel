<?php

namespace App\Modules\ComplianceEngine\Security;

use App\Modules\ComplianceEngine\Contracts\Security\CertificateInfo;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Parses X.509 certificates (PEM or bare base64 DER, as ZATCA returns them).
 */
final class CertificateService
{
    public function parse(string $certificate): CertificateInfo
    {
        $base64 = preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $certificate) ?? '';
        if (base64_decode($base64, true) === false) {
            throw new InvalidArgumentException('The certificate is not valid base64.');
        }

        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($base64, 64, "\n")."-----END CERTIFICATE-----\n";
        $parsed = openssl_x509_parse($pem);
        $publicKey = openssl_pkey_get_public($pem);
        if ($parsed === false || $publicKey === false) {
            throw new InvalidArgumentException('The certificate could not be parsed.');
        }

        return new CertificateInfo(
            base64: $base64,
            issuerName: $this->distinguishedName($parsed['issuer']),
            // PHP reports large serials in hex ("0x..."); the stamp needs the decimal form.
            serialNumber: (string) BigInteger::fromBase((string) $parsed['serialNumberHex'], 16),
            publicKeyPem: openssl_pkey_get_details($publicKey)['key'],
            notBefore: CarbonImmutable::createFromTimestampUTC($parsed['validFrom_time_t']),
            notAfter: CarbonImmutable::createFromTimestampUTC($parsed['validTo_time_t']),
            subject: $this->distinguishedName($parsed['subject']),
        );
    }

    /**
     * openssl_x509_parse lists RDNs in certificate order (least specific first) and groups
     * repeated attributes; the SDK writes them most specific first, comma separated.
     *
     * @param  array<string, string|list<string>>  $rdns
     */
    private function distinguishedName(array $rdns): string
    {
        $parts = [];
        foreach ($rdns as $attribute => $values) {
            foreach ((array) $values as $value) {
                $parts[] = "{$attribute}={$value}";
            }
        }

        return implode(', ', array_reverse($parts));
    }
}
