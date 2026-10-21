<?php

namespace App\Modules\ComplianceEngine\Contracts\Security;

/**
 * What an EGS unit signs with: a private key held by the KeyOperator and the certificate
 * (CSID) issued for it. The environment must match the one the key was stored for.
 */
final readonly class SigningCredential
{
    public function __construct(
        public string $keyReference,
        public string $environment,
        /** PEM or bare base64 DER. */
        public string $certificate,
    ) {}
}
