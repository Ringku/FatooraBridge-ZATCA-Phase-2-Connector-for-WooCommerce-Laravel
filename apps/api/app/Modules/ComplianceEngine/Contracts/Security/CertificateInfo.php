<?php

namespace App\Modules\ComplianceEngine\Contracts\Security;

use Carbon\CarbonImmutable;

final readonly class CertificateInfo
{
    public function __construct(
        /** DER certificate, base64 without PEM armour (as in ds:X509Certificate). */
        public string $base64,
        /** Issuer as "CN=..., DC=..." (most specific first), as written by the ZATCA SDK. */
        public string $issuerName,
        /** Decimal serial number. */
        public string $serialNumber,
        public string $publicKeyPem,
        public CarbonImmutable $notBefore,
        public CarbonImmutable $notAfter,
        public string $subject,
    ) {}

    public function pem(): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split($this->base64, 64, "\n")."-----END CERTIFICATE-----\n";
    }
}
