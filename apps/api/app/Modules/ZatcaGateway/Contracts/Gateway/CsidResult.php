<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

/**
 * A compliance or production CSID as issued by ZATCA.
 */
final readonly class CsidResult
{
    public function __construct(
        public string $requestId,
        public string $disposition,
        public GatewayCredential $credential,
    ) {}

    /** The token is base64 of the certificate's base64 DER text. */
    public function certificateBase64(): string
    {
        return (string) base64_decode($this->credential->binarySecurityToken, true);
    }
}
