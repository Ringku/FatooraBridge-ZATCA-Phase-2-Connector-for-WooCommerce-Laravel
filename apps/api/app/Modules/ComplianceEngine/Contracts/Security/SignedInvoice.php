<?php

namespace App\Modules\ComplianceEngine\Contracts\Security;

final readonly class SignedInvoice
{
    public function __construct(
        public string $xml,
        /** Base64 SHA-256 invoice hash: becomes the next document's PIH. */
        public string $invoiceHash,
        /** Base64 DER ECDSA signature over the hash (QR tag 7). */
        public string $signatureValue,
        public CertificateInfo $certificate,
    ) {}
}
